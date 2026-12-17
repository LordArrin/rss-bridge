<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function urljoin;

abstract class NginxBase extends BridgeAbstract
{
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        0 => [
            'source' => [
                'name' => 'Source',
                'type' => 'list',
                'values' => [
                    'Releases' => 'changes',
                    'News' => 'news',
                ],
                'defaultValue' => 'changes',
            ],
            'limit' => [
                'name' => 'Number of entries (max 20)',
                'type' => 'number',
                'defaultValue' => 5,
            ],
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                ],
                'defaultValue' => self::DEFAULT_PROXY_PROFILE,
                'title' => 'Server-side profile used for every request. Configure PROXY_PROFILE_CF_PROXY_URL first',
            ],
        ],
    ];

    private const int LIMIT_DEFAULT = 5;
    private const int LIMIT_MIN = 1;
    private const int LIMIT_MAX = 20;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int PROXY_TIMEOUT_MS = 120000;

    private const array CSS = [
        'wrapper' => 'font-size:14px; line-height:1.6; word-wrap:break-word;',
        'section' => 'margin:12px 0;',
        'heading' => 'margin:0 0 8px 0; font-size:16px; padding-left:12px; border-left:4px solid %s;',
        'ul' => 'display:block; float:none; clear:both; list-style-type:disc; padding-left:24px; margin:8px 0;',
        'li' => 'display:list-item; margin:4px 0; text-align:left;',
        'p' => 'margin:8px 0; text-align:left;',
        'code' => 'font-family:monospace; font-size:13px;',
    ];

    private const array COLORS = [
        'Security' => '#cf222e',
        'Feature' => '#1a7f37',
        'Bugfix' => '#0969da',
        'Change' => '#9a6700',
        'Workaround' => '#8250df',
        'Other' => '#6e7781',
    ];

    private const array PLURALS = [
        'Change' => 'Changes',
        'Feature' => 'Features',
        'Bugfix' => 'Bugfixes',
        'Workaround' => 'Workarounds',
    ];

    private const array KNOWN_CATEGORIES = ['Security', 'Feature', 'Change', 'Bugfix', 'Workaround'];

    abstract protected function getSoftwareName(): string;

    abstract protected function getNewsUrl(): string;

    abstract protected function getChangesUrl(): string;

    abstract protected function getTitlePrefix(): string;

    abstract protected function getUidPrefix(): string;

    public function collectData(): void
    {
        $limit = (int) ($this->getInput('limit') ?? self::LIMIT_DEFAULT);
        $limit = clamp($limit, self::LIMIT_MIN, self::LIMIT_MAX);

        match ((string) $this->getInput('source')) {
            'changes' => $this->collectChanges(),
            'news' => $this->collectNews(),
            default => throwClientException('Invalid source parameter. Use "changes" or "news".'),
        };

        usort($this->items, static fn(array $a, array $b): int => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));
        $this->items = array_slice($this->items, 0, $limit);

        if ($this->items === []) {
            throwServerException('No entries could be extracted. The source layout may have changed.');
        }
    }

    protected function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return $profile === 'cf' ? $profile : self::DEFAULT_PROXY_PROFILE;
    }

    /**
     * @param list<string> $headers
     */
    protected function fetchContents(string $url, array $headers = [], int $cacheTtl = self::CACHE_TIMEOUT): string
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getContents($url, $headers);
        }

        return getProtectedContents($url, $profile, [
            'headers' => $headers,
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => $cacheTtl,
        ]);
    }

    private function collectChanges(): void
    {
        $content = $this->fetchContents($this->getChangesUrl());
        if ($content === '') {
            throwServerException('Failed to load CHANGES');
        }

        $blocks = preg_split('/(?m)(?=^Changes with )/', $content);
        if ($blocks === false) {
            throwServerException('Failed to parse CHANGES');
        }

        $software = preg_quote($this->getSoftwareName(), '/');
        $headerPattern = '/^Changes with ' . $software . '\s+(\S+)\s+(\d{1,2}\s+\w+\s+\d{4})/';

        foreach ($blocks as $block) {
            $block = trim($block);
            if ($block === '') {
                continue;
            }

            if (preg_match($headerPattern, $block, $m) !== 1) {
                continue;
            }

            $version = $m[1];
            $changes = substr($block, strlen($m[0]));

            $categories = $this->groupItemsByCategory($this->parseChangeItems($changes));
            if ($categories === []) {
                continue;
            }

            $item = [
                'uri' => $this->getChangesUrl(),
                'title' => $this->getTitlePrefix() . ' ' . $version,
                'content' => $this->buildCategoriesHtml($categories),
                'uid' => $this->getUidPrefix() . '-' . $version,
            ];

            $timestamp = strtotime($m[2]);
            if ($timestamp !== false) {
                $item['timestamp'] = $timestamp;
            }

            $this->items[] = $item;
        }
    }

    /**
     * @return list<string>
     */
    private function parseChangeItems(string $changes): array
    {
        $items = [];
        $current = '';

        foreach (explode("\n", $changes) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            if (str_starts_with($trimmed, '*) ') === true) {
                if ($current !== '') {
                    $items[] = $this->normalizeItem($current);
                }
                $current = substr($trimmed, 3);
            } else {
                $current .= ' ' . $trimmed;
            }
        }

        if ($current !== '') {
            $items[] = $this->normalizeItem($current);
        }

        return array_values(array_filter($items, static fn(string $item): bool => $item !== ''));
    }

    private function normalizeItem(string $item): string
    {
        $item = (string) preg_replace('/Thanks to [^.]+\./', '', $item);

        return trim((string) preg_replace('/\s+/', ' ', trim($item)));
    }

    /**
     * @param list<string> $items
     * @return array<string, list<string>>
     */
    private function groupItemsByCategory(array $items): array
    {
        $categories = [];
        $known = implode('|', self::KNOWN_CATEGORIES);

        foreach ($items as $item) {
            if (preg_match('/^(' . $known . ')\b[^:]*:\s*(.+)$/s', $item, $m) === 1) {
                $categories[$m[1]][] = $this->capitalizeFirst($m[2]);
                continue;
            }

            $categories['Other'][] = $this->capitalizeFirst($item);
        }

        return $categories;
    }

    /**
     * @param array<string, list<string>> $categories
     */
    private function buildCategoriesHtml(array $categories): string
    {
        $html = '<div style="' . self::CSS['wrapper'] . '">';

        foreach ($categories as $categoryName => $items) {
            $color = self::COLORS[$categoryName] ?? self::COLORS['Other'];
            $label = $this->getPluralCategory($categoryName, count($items));

            $html .= '<div style="' . self::CSS['section'] . '">';
            $html .= '<h3 style="' . sprintf(self::CSS['heading'], $color) . '">' . e($label) . '</h3>';
            $html .= '<ul style="' . self::CSS['ul'] . '">';

            foreach ($items as $item) {
                $html .= '<li style="' . self::CSS['li'] . '">' . e($item) . '</li>';
            }

            $html .= '</ul></div>';
        }

        return $html . '</div>';
    }

    private function getPluralCategory(string $category, int $count): string
    {
        if ($category === 'Security' || $count === 1) {
            return $category;
        }

        return self::PLURALS[$category] ?? $category . 's';
    }

    private function capitalizeFirst(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        return mb_strtoupper(mb_substr($text, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($text, 1, null, 'UTF-8');
    }

    private function collectNews(): void
    {
        $newsUrl = $this->getNewsUrl();
        $html = $this->fetchContents($newsUrl);
        if ($html === '') {
            throwServerException('Failed to load news page');
        }

        $dom = parseHtmlDocument($html);
        $newsTable = $dom->querySelector('table.news');
        $newsTable ??= $dom->querySelector('table');

        if ($newsTable === null) {
            throwServerException('News table not found');
        }

        foreach ($newsTable->querySelectorAll('tr') as $row) {
            $dateCell = $row->querySelector('td');
            $bodyCell = $dateCell?->nextElementSibling;
            if ($dateCell === null || $bodyCell === null) {
                continue;
            }

            $dateText = trim($dateCell->textContent ?? '');
            if ($dateText === '' || trim($bodyCell->textContent ?? '') === '') {
                continue;
            }

            $body = parseHtmlFragment($bodyCell->innerHTML)?->querySelector('body');
            if ($body === null) {
                continue;
            }

            $product = $this->prepareNewsBody($body, $newsUrl);
            $content = $body->innerHTML;
            if ($content === '') {
                continue;
            }

            $uid = $this->getUidPrefix() . '-news-' . $dateText;
            if ($product !== '') {
                $uid .= '-' . $product;
            }

            $item = [
                'uri' => $newsUrl,
                'title' => 'Update ' . $dateText,
                'content' => break_annoying_html_tags('<div style="' . self::CSS['wrapper'] . '">' . $content . '</div>'),
                'uid' => $uid,
            ];

            $timestamp = strtotime($dateText);
            if ($timestamp !== false) {
                $item['timestamp'] = $timestamp;
            }

            $this->items[] = $item;
        }
    }

    private function prepareNewsBody(\Dom\Element $body, string $newsUrl): string
    {
        $product = '';
        $firstLink = $body->querySelector('a[href]');
        if ($firstLink !== null) {
            $product = trim($firstLink->textContent ?? '');
        }

        foreach ($body->querySelectorAll('a') as $anchor) {
            $href = trim($anchor->getAttribute('href') ?? '');
            if ($href === '') {
                $children = [];
                foreach ($anchor->childNodes as $child) {
                    $children[] = $child;
                }

                $anchor->replaceWith(...$children);
                continue;
            }

            $anchor->setAttribute('href', urljoin($newsUrl, $href));
            $anchor->setAttribute('rel', 'noopener');
        }

        foreach ($body->querySelectorAll('p') as $paragraph) {
            $paragraph->setAttribute('style', self::CSS['p']);
        }

        foreach ($body->querySelectorAll('code') as $code) {
            $code->setAttribute('style', self::CSS['code']);
        }

        return $product;
    }
}
