<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function urljoin;

final class FirefoxReleaseNotesBridge extends BridgeAbstract
{
    public const NAME = 'Firefox Release Notes';
    public const URI = 'https://www.firefox.com/en-US/releases/';
    public const DESCRIPTION = 'Returns recent Firefox releases with changelogs for each version';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [];

    private const int RELEASE_LIMIT = 8;
    private const int RELEASE_NOTES_CACHE_TTL = 604800;
    private const int RELEASES_LIST_CACHE_TTL = 86400;

    private const string LIST_CACHE_KEY = 'firefox_releases_list';
    private const string NOTES_CACHE_PREFIX = 'firefox_release_notes_';

    private const string VERSION_PATTERN = '/\/firefox\/([\d.]+)\/releasenotes\//';

    private const array DATE_PATTERNS = [
        '/([A-Z][a-z]+ \d{1,2}, \d{4})/',
        '/(\d{1,2} [A-Z][a-z]+ \d{4})/',
        '/(\d{4}-\d{2}-\d{2})/',
    ];

    private const array JUNK_SELECTORS = [
        'script',
        'style',
        'noscript',
        'iframe',
        '.fl-icon',
        '.release-note-progressive-rollout-indicator',
    ];

    private const array EXCLUDED_SECTIONS = ['community'];

    private const array SECTION_COLORS = [
        'new' => '#7542E5',
        'fixed' => '#FF9400',
        'changed' => '#E31587',
        'developer' => '#3F2596',
        'html5' => '#9059FF',
        'labs' => '#FF7139',
        'known' => '#C45A00',
        'security' => '#D70022',
        'enterprise' => '#4A3428',
    ];

    private const string FALLBACK_SECTION_COLOR = '#592ACB';

    private const array IMG_DROP_ATTRIBUTES = ['width', 'height', 'srcset', 'sizes', 'align', 'hspace', 'vspace', 'border'];

    private const array CSS = [
        'section' => 'margin:12px 0;',
        'heading' => 'margin:0 0 8px 0; font-size:15px; font-weight:700; padding-left:12px; border-left:4px solid %s;',
        'body' => 'padding-left:12px;',
        'ul' => 'display:block; float:none; clear:both; list-style-type:disc; margin:8px 0; padding-left:24px;',
        'ol' => 'display:block; float:none; clear:both; list-style-type:decimal; margin:8px 0; padding-left:24px;',
        'li' => 'display:list-item; margin:6px 0; text-align:left;',
        'p' => 'margin:8px 0; text-align:left;',
        'subheading' => 'margin:10px 0 6px 0; font-size:14px; font-weight:700; text-align:left;',
        'code' => 'font-family:monospace; font-size:13px;',
        'img' => 'display:block; float:none; clear:both; max-width:1200px; width:auto; height:auto; margin:12px 0;',
    ];

    public function collectData(): void
    {
        foreach ($this->prepareReleases() as $release) {
            $this->items[] = $this->buildReleaseItem($release);
        }

        usort($this->items, static fn(array $a, array $b): int => (int) ($b['timestamp'] ?? 0) <=> (int) ($a['timestamp'] ?? 0));
    }

    /**
     * @return list<array{version: string, url: string}>
     */
    private function prepareReleases(): array
    {
        $unique = [];
        foreach ($this->fetchReleaseLinks() as $release) {
            $unique[$release['url']] = $release;
        }

        return array_slice(array_values($unique), 0, self::RELEASE_LIMIT);
    }

    /**
     * @return list<array{version: string, url: string}>
     */
    private function fetchReleaseLinks(): array
    {
        $cached = $this->releaseList($this->loadCacheValue(self::LIST_CACHE_KEY));
        if ($cached !== []) {
            return $cached;
        }

        $html = getContents(self::URI);
        if ($html === '') {
            throwServerException('Failed to load the Firefox releases page.');
        }

        $releases = [];
        foreach (parseHtmlDocument($html)->querySelectorAll('a[href*="/firefox/"][href*="/releasenotes/"]') as $link) {
            $href = trim($link->getAttribute('href') ?? '');
            if (preg_match(self::VERSION_PATTERN, $href, $matches) === 1) {
                $releases[] = [
                    'version' => $matches[1],
                    'url' => urljoin(self::URI, $href),
                ];
            }
        }

        if ($releases === []) {
            throwServerException('No release notes links found. The releases page layout may have changed.');
        }

        $this->saveCacheValue(self::LIST_CACHE_KEY, $releases, self::RELEASES_LIST_CACHE_TTL);

        return $releases;
    }

    /**
     * @return list<array{version: string, url: string}>
     */
    private function releaseList(mixed $value): array
    {
        if (is_array($value) === false) {
            return [];
        }

        $releases = [];
        foreach ($value as $entry) {
            if (is_array($entry) === false) {
                continue;
            }

            $version = $entry['version'] ?? null;
            $url = $entry['url'] ?? null;

            if (is_string($version) === true && $version !== '' && is_string($url) === true && $url !== '') {
                $releases[] = ['version' => $version, 'url' => $url];
            }
        }

        return $releases;
    }

    /**
     * @param array{version: string, url: string} $release
     * @return array<string, mixed>
     */
    private function buildReleaseItem(array $release): array
    {
        $item = [
            'title' => 'Firefox ' . $release['version'],
            'uri' => $release['url'],
            'uid' => $release['url'],
        ];

        $html = $this->releaseNotesHtml($release['url']);
        if ($html === '') {
            $item['content'] = $this->unavailableContent($release['url']);

            return $item;
        }

        $dom = parseHtmlDocument($html);

        $timestamp = $this->extractReleaseDate($dom);
        if ($timestamp !== null) {
            $item['timestamp'] = $timestamp;
        }

        $content = $this->buildReleaseContent($dom, $release['url']);
        $item['content'] = $content !== '' ? break_annoying_html_tags($content) : $this->unavailableContent($release['url']);

        return $item;
    }

    private function releaseNotesHtml(string $url): string
    {
        $cacheKey = self::NOTES_CACHE_PREFIX . md5($url);
        $cached = $this->loadCacheValue($cacheKey);

        if (is_string($cached) === true && $cached !== '') {
            return $cached;
        }

        try {
            $html = getContents($url);
        } catch (\HttpException $e) {
            $this->logger?->warning('Firefox release notes fetch failed: ' . $e->getMessage());

            return '';
        }

        if ($html === '') {
            return '';
        }

        $this->saveCacheValue($cacheKey, $html, self::RELEASE_NOTES_CACHE_TTL);

        return $html;
    }

    private function unavailableContent(string $url): string
    {
        return '<p style="' . self::CSS['p'] . '">Changelog is unavailable. <a href="' . e($url) . '" rel="noopener">Read the release notes on firefox.com</a>.</p>';
    }

    private function extractReleaseDate(\Dom\HTMLDocument $html): ?int
    {
        $dateElement = $html->querySelector('.c-release-date');
        if ($dateElement !== null) {
            $timestamp = strtotime(self::text($dateElement));
            if ($timestamp !== false) {
                return $timestamp;
            }
        }

        $timeTag = $html->querySelector('time');
        if ($timeTag !== null) {
            $datetime = trim($timeTag->getAttribute('datetime') ?? '');
            $timestamp = strtotime($datetime !== '' ? $datetime : self::text($timeTag));
            if ($timestamp !== false) {
                return $timestamp;
            }
        }

        $pageText = $html->documentElement->textContent ?? '';
        foreach (self::DATE_PATTERNS as $pattern) {
            if (preg_match($pattern, $pageText, $matches) === 1) {
                $timestamp = strtotime($matches[1]);
                if ($timestamp !== false) {
                    return $timestamp;
                }
            }
        }

        return null;
    }

    private function buildReleaseContent(\Dom\HTMLDocument $html, string $base): string
    {
        $parts = [];

        $firstText = $html->querySelector('.c-release-first-text');
        if ($firstText !== null) {
            $cleaned = $this->cleanHtml($firstText->innerHTML, $base);
            if ($cleaned !== '') {
                $parts[] = $cleaned;
            }
        }

        $notesBlock = $html->querySelector('section.c-release-notes');
        if ($notesBlock === null) {
            return implode('', $parts);
        }

        foreach ($notesBlock->querySelectorAll('div[id].mzp-l-content') as $div) {
            $sectionId = $div->getAttribute('id') ?? '';
            if (in_array($sectionId, self::EXCLUDED_SECTIONS, true) === true) {
                continue;
            }

            $heading = $div->querySelector('.fl-c-release-notes-heading');
            if ($heading === null) {
                continue;
            }

            $title = self::text($heading);
            if ($title === '') {
                continue;
            }

            $items = [];
            foreach ($div->querySelectorAll('li.release-note') as $note) {
                $content = $note->querySelector('.release-note-content');
                if ($content === null) {
                    continue;
                }

                $cleaned = $this->cleanHtml($content->innerHTML, $base);
                if ($cleaned !== '') {
                    $items[] = $cleaned;
                }
            }

            if ($items !== []) {
                $parts[] = $this->buildSection($sectionId, $title, $items);
            }
        }

        return implode('', $parts);
    }

    /**
     * @param list<string> $items
     */
    private function buildSection(string $sectionId, string $title, array $items): string
    {
        $color = self::SECTION_COLORS[$sectionId] ?? self::FALLBACK_SECTION_COLOR;

        $html = '<div style="' . self::CSS['section'] . '">';
        $html .= '<h3 style="' . sprintf(self::CSS['heading'], $color) . '">' . e($title) . '</h3>';
        $html .= '<div style="' . self::CSS['body'] . '"><ul style="' . self::CSS['ul'] . '">';

        foreach ($items as $item) {
            $html .= '<li style="' . self::CSS['li'] . '">' . $item . '</li>';
        }

        return $html . '</ul></div></div>';
    }

    private function cleanHtml(string $html, string $base): string
    {
        if (trim($html) === '') {
            return '';
        }

        $body = parseHtmlFragment($html)?->querySelector('body');
        if ($body === null) {
            return '';
        }

        foreach ($body->querySelectorAll(implode(', ', self::JUNK_SELECTORS)) as $junk) {
            $junk->remove();
        }

        foreach ($body->querySelectorAll('a') as $link) {
            $href = trim($link->getAttribute('href') ?? '');

            if ($href === '') {
                $children = [];
                foreach ($link->childNodes as $child) {
                    $children[] = $child;
                }

                $link->replaceWith(...$children);
                continue;
            }

            $link->setAttribute('href', urljoin($base, $href));
            $link->setAttribute('rel', 'noopener');
        }

        foreach ($body->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src === '') {
                $img->remove();
                continue;
            }

            $img->setAttribute('src', urljoin($base, $src));

            foreach (self::IMG_DROP_ATTRIBUTES as $attribute) {
                $img->removeAttribute($attribute);
            }

            $img->setAttribute('style', self::CSS['img']);
            $img->setAttribute('loading', 'lazy');
        }

        foreach ($body->querySelectorAll('*') as $element) {
            $element->removeAttribute('class');
            $element->removeAttribute('id');

            $style = match ($element->localName) {
                'p' => self::CSS['p'],
                'ul' => self::CSS['ul'],
                'ol' => self::CSS['ol'],
                'li' => self::CSS['li'],
                'code' => self::CSS['code'],
                'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => self::CSS['subheading'],
                default => '',
            };

            if ($style !== '') {
                $element->setAttribute('style', $style);
            }
        }

        $wrapper = $body->firstElementChild;

        return trim($wrapper !== null ? $wrapper->innerHTML : $body->innerHTML);
    }

    private static function text(\Dom\Element $element): string
    {
        $text = $element->textContent ?? '';
        $collapsed = preg_replace('/\s+/u', ' ', $text);

        return trim(is_string($collapsed) === true ? $collapsed : $text);
    }
}
