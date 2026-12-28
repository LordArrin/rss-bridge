<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\GithubClient;

use function e;
use function matches_keyword_rules;
use function sanitize_dom_element_attributes;
use function urljoin;

final class GitHubReleaseBridge extends BridgeAbstract
{
    public const NAME = 'GitHub Releases';
    public const URI = 'https://github.com';
    public const DESCRIPTION = 'Returns releases for a GitHub repository (excluding tag-only entries)';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const int DEFAULT_LIMIT = 10;
    private const int MAX_LIMIT = 100;

    private const array FILE_UNITS = ['B', 'KB', 'MB', 'GB', 'TB'];

    private const array ALLOWED_TAGS = [
        'div', 'a', 'p', 'ul', 'ol', 'li', 'strong', 'em', 'code', 'pre', 'blockquote', 'span',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'br', 'hr', 'img', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
        'picture', 'source', 'figure', 'figcaption', 'del', 'details', 'summary',
    ];

    private const array DROP_TAGS = ['script', 'style', 'iframe', 'object', 'embed', 'applet', 'svg', 'math', 'link', 'meta', 'base', 'template'];

    private const array ALLOWED_ATTRIBUTES = [
        'table' => ['style'],
        'th' => ['style', 'align'],
        'td' => ['style', 'align'],
        'img' => ['src', 'srcset', 'alt', 'title', 'width', 'height'],
        'source' => ['src', 'srcset', 'type', 'media'],
        'details' => ['open'],
    ];

    private const array CSS = [
        'wrapper' => 'font-size:14px; line-height:1.6; word-wrap:break-word;',
        'ul' => 'list-style-type:disc; padding-left:24px;',
        'ol' => 'list-style-type:decimal; padding-left:24px;',
        'pre' => 'padding:12px;border-radius:6px;overflow-x:auto;font-size:13px;line-height:1.45;margin:8px 0',
        'pre_code' => 'background:transparent;padding:0;font-size:inherit',
        'code' => 'background:rgba(175,184,193,0.2);padding:2px 4px;border-radius:4px;font-size:85%',
        'img' => 'max-width:1200px;height:auto;display:block;margin:8px 0',
        'alert' => 'margin:12px 0;padding:4px 0 4px 12px;border-left:4px solid %s',
        'alert_title' => 'margin:0 0 8px 0;font-weight:700;color:%s',
    ];

    private const array ALERT_COLORS = [
        'NOTE' => '#0969da',
        'TIP' => '#1a7f37',
        'IMPORTANT' => '#8250df',
        'WARNING' => '#9a6700',
        'CAUTION' => '#cf222e',
    ];

    public const PARAMETERS = [[
        'owner' => [
            'name' => 'Owner',
            'type' => 'text',
            'required' => true,
            'exampleValue' => 'immich-app',
        ],
        'repo' => [
            'name' => 'Repository',
            'type' => 'text',
            'required' => true,
            'exampleValue' => 'immich',
        ],
        'pre_release' => [
            'name' => 'Include pre-releases',
            'type' => 'checkbox',
            'defaultValue' => false,
        ],
        'hide_assets' => [
            'name' => 'Hide attachments',
            'type' => 'checkbox',
            'defaultValue' => false,
        ],
        'downloads_filter' => [
            'name' => 'Filter downloads',
            'type' => 'text',
            'title' => 'Comma-separated patterns (OR). + joins with AND, * is a wildcard, -prefix excludes. Empty shows all.',
            'exampleValue' => '*.apk, -*.zip',
        ],
        'limit' => [
            'name' => 'Posts limit',
            'type' => 'number',
            'defaultValue' => self::DEFAULT_LIMIT,
        ],
    ]];

    private ?GithubClient $client = null;

    public function collectData(): void
    {
        $owner = trim((string) $this->getInput('owner'));
        $repo = trim((string) $this->getInput('repo'));
        if ($owner === '' || $repo === '') {
            throwClientException('Owner and repository are required.');
        }

        $includePrereleases = (bool) $this->getInput('pre_release');
        $hideAssets = (bool) $this->getInput('hide_assets');
        $downloadsFilter = trim((string) $this->getInput('downloads_filter'));
        $limit = clamp((int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT), 1, self::MAX_LIMIT);

        try {
            $releases = $this->client()->fetchReleases($owner, $repo);
        } catch (\HttpException $e) {
            throw $e;
        } catch (\Exception $e) {
            throwServerException($e->getMessage());
        }

        foreach ($releases as $release) {
            if (count($this->items) >= $limit) {
                break;
            }

            if ($this->shouldSkipRelease($release, $includePrereleases) === true) {
                continue;
            }

            $this->items[] = $this->buildReleaseItem($release, $owner, $repo, $hideAssets, $downloadsFilter);
        }

        if ($this->items === []) {
            throwServerException('No releases found.');
        }
    }

    public function getName(): string
    {
        $owner = trim((string) $this->getInput('owner'));
        $repo = trim((string) $this->getInput('repo'));

        return $owner !== '' && $repo !== '' ? $owner . '/' . $repo . ' - Releases' : parent::getName();
    }

    public function getURI(): string
    {
        $owner = trim((string) $this->getInput('owner'));
        $repo = trim((string) $this->getInput('repo'));

        return $owner !== '' && $repo !== '' ? $this->releasesUrl($owner, $repo) : parent::getURI();
    }

    private function client(): GithubClient
    {
        if ($this->client === null) {
            if ($this->cache === null || $this->logger === null) {
                throwServerException('Cache and logger services are required for GitHub API requests.');
            }

            $this->client = new GithubClient($this->cache, $this->logger);
        }

        return $this->client;
    }

    private function releasesUrl(string $owner, string $repo): string
    {
        return self::URI . '/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/releases';
    }

    /**
     * @param array<string, mixed> $release
     */
    private function shouldSkipRelease(array $release, bool $includePrereleases): bool
    {
        if (($release['draft'] ?? false) === true) {
            return true;
        }

        return ($release['prerelease'] ?? false) === true && $includePrereleases === false;
    }

    /**
     * @param array<string, mixed> $release
     * @return array<string, mixed>
     */
    private function buildReleaseItem(array $release, string $owner, string $repo, bool $hideAssets, string $downloadsFilter): array
    {
        $tagName = $this->str($release, 'tag_name');
        $name = $this->str($release, 'name');
        $title = $name !== '' ? $name : ($tagName !== '' ? $tagName : 'Untitled');

        $body = $this->str($release, 'body');
        if ($body === '' && $tagName !== '') {
            $body = $this->client()->fetchTagCommitMessage($owner, $repo, $tagName);
        }

        $content = $body !== '' ? $this->renderBody($body, $owner, $repo) : '';

        if ($hideAssets === false) {
            $content .= $this->buildAssetsBlock($this->filterArrays($release['assets'] ?? []), $downloadsFilter);
        }

        $uri = $this->str($release, 'html_url');
        if ($uri === '') {
            $uri = $tagName !== '' ? $this->releasesUrl($owner, $repo) . '/tag/' . rawurlencode($tagName) : $this->releasesUrl($owner, $repo);
        }

        $item = [
            'title' => $title,
            'uri' => $uri,
            'content' => $content,
        ];

        $uid = $tagName !== '' ? $tagName : $this->str($release, 'id');
        if ($uid !== '') {
            $item['uid'] = $uid;
        }

        if ($tagName !== '') {
            $item['categories'] = [$tagName];
        }

        $author = $release['author'] ?? null;
        if (is_array($author) === true) {
            $login = $this->str($author, 'login');
            if ($login !== '') {
                $item['author'] = $login;
            }
        }

        $date = $this->str($release, 'published_at');
        if ($date === '') {
            $date = $this->str($release, 'created_at');
        }
        $timestamp = $date !== '' ? strtotime($date) : false;
        if ($timestamp !== false && $timestamp > 0) {
            $item['timestamp'] = $timestamp;
        }

        return $item;
    }

    /**
     * @param list<array<string, mixed>> $assets
     */
    private function buildAssetsBlock(array $assets, string $downloadsFilter): string
    {
        $links = [];

        foreach ($assets as $asset) {
            $url = $this->str($asset, 'browser_download_url');
            $name = $this->str($asset, 'name');
            if ($url === '' || $name === '') {
                continue;
            }

            if ($downloadsFilter !== '' && matches_keyword_rules($name, $downloadsFilter) === false) {
                continue;
            }

            $size = $this->formatFileSize((int) ($asset['size'] ?? 0));
            $label = e($name) . ($size !== '' ? ' (' . e($size) . ')' : '');
            $links[] = '<li><a href="' . e($url) . '">' . $label . '</a></li>';
        }

        if ($links === []) {
            return '';
        }

        return '<h3>Downloads</h3><ul style="' . self::CSS['ul'] . '">' . implode('', $links) . '</ul>';
    }

    private function formatFileSize(int $bytes): string
    {
        if ($bytes <= 0) {
            return '';
        }

        $index = 0;
        $size = (float) $bytes;

        while ($size >= 1024 && $index < count(self::FILE_UNITS) - 1) {
            $size /= 1024;
            $index++;
        }

        return round($size, 2) . ' ' . self::FILE_UNITS[$index];
    }

    private function renderBody(string $markdown, string $owner, string $repo): string
    {
        $html = GithubClient::renderGitHubMarkdown($markdown, $owner, $repo);

        $body = parseHtmlDocument($html)->querySelector('body');
        if ($body === null) {
            return '';
        }

        $this->dropDangerousElements($body);
        $this->unwrapUnknownElements($body);
        $this->absolutizeUrls($body);
        $this->shortenAutoLinks($body, $owner, $repo);
        $this->convertAlerts($body);
        $this->applyListStyles($body);

        foreach ($body->querySelectorAll('*') as $element) {
            sanitize_dom_element_attributes($element, self::ALLOWED_ATTRIBUTES);
        }

        $this->applyCodeStyles($body);
        $this->applyImageStyles($body);

        return sprintf('<div style="%s">%s</div>', self::CSS['wrapper'], $body->innerHTML);
    }

    /**
     * Convert GitHub alert blockquotes ([!NOTE], [!WARNING], ...) into styled alert boxes.
     * Works on the rendered DOM, so escaped markers (\[!WARNING\]) and inner markdown are handled.
     */
    private function convertAlerts(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('blockquote') as $quote) {
            $first = $quote->firstElementChild;
            if ($first === null || $first->localName !== 'p') {
                continue;
            }

            $textNode = $first->firstChild;
            if ($textNode instanceof \Dom\Text === false) {
                continue;
            }

            $text = $textNode->textContent ?? '';
            if (preg_match('/^\[!(NOTE|TIP|IMPORTANT|WARNING|CAUTION)\][ \t]*(?:\r?\n|$)/i', $text, $matches) !== 1) {
                continue;
            }

            $type = strtoupper($matches[1]);
            $color = self::ALERT_COLORS[$type] ?? '#666666';

            $remainder = substr($text, strlen($matches[0]));
            if (trim($remainder) === '') {
                $textNode->remove();
                if (trim($first->textContent ?? '') === '' && $first->firstElementChild === null) {
                    $first->remove();
                }
            } else {
                $textNode->textContent = $remainder;
            }

            $document = $quote->ownerDocument;
            if ($document === null) {
                continue;
            }

            $alert = $document->createElement('div');
            $alert->setAttribute('style', sprintf(self::CSS['alert'], $color));

            $title = $document->createElement('p');
            $title->setAttribute('style', sprintf(self::CSS['alert_title'], $color));
            $title->textContent = ucfirst(strtolower($type));
            $alert->append($title);

            $children = [];
            foreach ($quote->childNodes as $child) {
                $children[] = $child;
            }
            $alert->append(...$children);

            $quote->replaceWith($alert);
        }
    }

    private function applyCodeStyles(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('pre') as $pre) {
            $pre->setAttribute('style', self::CSS['pre']);
            foreach ($pre->querySelectorAll('code') as $code) {
                $code->setAttribute('style', self::CSS['pre_code']);
            }
        }

        foreach ($body->querySelectorAll('code') as $code) {
            $parent = $code->parentElement;
            if ($parent !== null && $parent->localName === 'pre') {
                continue;
            }

            $code->setAttribute('style', self::CSS['code']);
        }
    }

    private function applyImageStyles(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('img') as $img) {
            $img->setAttribute('style', self::CSS['img']);
            $img->removeAttribute('align');
        }
    }

    private function dropDangerousElements(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll(implode(', ', self::DROP_TAGS)) as $element) {
            $element->remove();
        }
    }

    private function unwrapUnknownElements(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('*') as $element) {
            if ($element->isConnected === false || in_array($element->localName, self::ALLOWED_TAGS, true) === true) {
                continue;
            }

            $children = [];
            foreach ($element->childNodes as $child) {
                $children[] = $child;
            }

            $element->replaceWith(...$children);
        }
    }

    private function absolutizeUrls(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('a[href], img[src], source[src]') as $element) {
            foreach (['href', 'src'] as $attribute) {
                $value = $element->getAttribute($attribute) ?? '';
                if (str_starts_with($value, '/') === true) {
                    $element->setAttribute($attribute, urljoin(self::URI, $value));
                }
            }
        }

        foreach ($body->querySelectorAll('img[srcset], source[srcset]') as $element) {
            $srcset = $element->getAttribute('srcset') ?? '';
            if ($srcset !== '') {
                $element->setAttribute('srcset', $this->absolutizeSrcset($srcset));
            }
        }
    }

    private function absolutizeSrcset(string $srcset): string
    {
        $candidates = [];

        foreach (explode(',', $srcset) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '') {
                continue;
            }

            $parts = preg_split('/\s+/', $candidate, 2);
            if ($parts === false || $parts[0] === '') {
                continue;
            }

            $url = str_starts_with($parts[0], '/') === true ? urljoin(self::URI, $parts[0]) : $parts[0];
            $candidates[] = $url . (isset($parts[1]) === true ? ' ' . trim($parts[1]) : '');
        }

        return implode(', ', $candidates);
    }

    private function shortenAutoLinks(\Dom\Element $body, string $owner, string $repo): void
    {
        $base = preg_quote(self::URI, '~');
        $own = preg_quote($owner, '~');
        $repository = preg_quote($repo, '~');

        foreach ($body->querySelectorAll('a[href]') as $link) {
            $href = $link->getAttribute('href') ?? '';
            if ($href === '' || trim($link->textContent ?? '') !== $href) {
                continue;
            }

            if (preg_match('~^' . $base . '/' . $own . '/' . $repository . '/(?:issues|pull)/(\d+)(?:[/?#].*)?$~i', $href, $matches) === 1) {
                $link->textContent = '#' . $matches[1];
            } elseif (preg_match('~^' . $base . '/([^/]+)/([^/]+)/(?:issues|pull)/(\d+)(?:[/?#].*)?$~i', $href, $matches) === 1) {
                $link->textContent = $matches[1] . '/' . $matches[2] . '#' . $matches[3];
            } elseif (preg_match('~^' . $base . '/([a-zA-Z0-9](?:[a-zA-Z0-9]|-(?=[a-zA-Z0-9])){0,38})$~', $href, $matches) === 1) {
                $link->textContent = '@' . $matches[1];
            }
        }
    }

    private function applyListStyles(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('ul, ol') as $list) {
            $existing = trim($list->getAttribute('style') ?? '');
            $extra = $list->localName === 'ul' ? self::CSS['ul'] : self::CSS['ol'];
            $list->setAttribute('style', $existing !== '' ? $existing . ' ' . $extra : $extra);
        }
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function str(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (is_string($value) === true) {
            return trim($value);
        }

        return is_int($value) === true ? (string) $value : '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filterArrays(mixed $value): array
    {
        if (is_array($value) === false) {
            return [];
        }

        return array_values(array_filter($value, static fn(mixed $item): bool => is_array($item) === true));
    }
}
