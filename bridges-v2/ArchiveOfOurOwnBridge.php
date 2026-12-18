<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\FeedParser;
use RSSBridge\Http\FeedDeadline;

use function break_annoying_html_tags;
use function e;
use function media_embed_parse_size;
use function sanitize_image;
use function sanitize_image_placeholder;
use function strip_invisible_unicode;
use function urljoin;

final class ArchiveOfOurOwnBridge extends BridgeAbstract
{
    public const NAME = 'Archive of Our Own';
    public const URI = 'https://archiveofourown.org/';
    public const DESCRIPTION = 'Returns works by an author, chapter updates of a work, or admin news posts on Archive of Our Own';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const int PROXY_TIMEOUT_MS = 120000;
    private const int MIN_PROXY_TIMEOUT_MS = 5000;
    private const float FETCH_RESERVE_SECONDS = 3.0;
    private const int MEDIA_CACHE_TTL = 2592000;
    private const int ICON_CELL = 25;
    private const int POST_IMAGE_MAX_WIDTH = 800;
    private const string DEFAULT_PROXY = 'direct';
    private const string ICON_PATH = 'images/skins/iconsets/default/';

    // AO3 asked to be identified as a bot, rather than imitating a browser (https://github.com/RSS-Bridge/rss-bridge/issues/3188)
    private const array HEADERS = [
        'User-Agent: rss-bridge bot (https://github.com/LordArrin/rss-bridge)',
        // Empty values make curl drop curl-impersonate's browser-only headers
        'Sec-Ch-Ua:',
        'Sec-Ch-Ua-Mobile:',
        'Sec-Ch-Ua-Platform:',
        'Sec-Fetch-Dest:',
        'Sec-Fetch-Mode:',
        'Sec-Fetch-Site:',
        'Sec-Fetch-User:',
        'Upgrade-Insecure-Requests:',
        'Priority:',
    ];

    private const array CSS = [
        'wrapper' => 'font-size:14px;line-height:1.6;word-wrap:break-word',
        'icons' => 'display:block;width:auto;height:auto;margin:0 0 10px 0',
        'summary' => 'margin:0',
        'stats' => 'margin:1.6em 0 0 0;font-size:0.9em;line-height:1.5',
        'read' => 'margin:1.6em 0 0 0',
        'button' => 'display:inline-block;padding:6px 16px;background:#0d6efd;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:600',
        'postimg' => 'display:block;float:none;max-width:100%;height:auto;margin:8px 0',
        'figure' => 'margin:8px 0',
    ];

    public const PARAMETERS = [
        'Author' => [
            'author' => [
                'name' => 'Author',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'Blackmarch',
                'title' => 'Author name or profile URL like https://archiveofourown.org/users/Blackmarch (pseud URLs work too)',
            ],
            'query' => [
                'name' => 'Search within works',
                'type' => 'text',
                'required' => false,
                'exampleValue' => 'yellow',
                'title' => 'Optional. Uses the built-in AO3 work search to filter works by this author, sorted by date updated',
            ],
            'hide_icons' => [
                'name' => 'Hide icons',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Do not show the rating / category / warning / completion icons',
            ],
        ],
        'Work' => [
            'work' => [
                'name' => 'Work',
                'type' => 'text',
                'required' => true,
                'exampleValue' => '29834316',
                'title' => 'Work ID or URL like https://archiveofourown.org/works/29834316 (chapter and navigate URLs work too)',
            ],
        ],
        'Admin posts' => [],
        'global' => [
            'enable_bot' => [
                'name' => 'Enable bot',
                'type' => 'checkbox',
                'defaultValue' => true,
                'title' => 'Identify as the rss-bridge bot instead of imitating a browser (as AO3 asks). Works with Direct and Cloudflare WARP; not compatible with Trawl',
            ],
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'defaultValue' => self::DEFAULT_PROXY,
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                    'Trawl' => 'trawl',
                ],
                'title' => 'How to reach AO3. Direct works in most cases; use cf or trawl if the site challenges or rate-limits you',
            ],
        ],
    ];

    private string $authorName = '';
    private string $workId = '';
    private string $workTitle = '';
    private string $proxyProfile = self::DEFAULT_PROXY;

    public function getIcon(): string
    {
        return self::URI . 'favicon.ico';
    }

    public function getName(): string
    {
        if ($this->queriedContext === 'Admin posts') {
            return 'Admin posts — Archive of Our Own';
        }

        if ($this->queriedContext === 'Work' && $this->workTitle !== '') {
            return $this->authorName !== '' ? $this->workTitle . ' — ' . $this->authorName : $this->workTitle;
        }

        return $this->authorName !== '' ? $this->authorName . ' — Archive of Our Own' : self::NAME;
    }

    public function getURI(): string
    {
        if ($this->queriedContext === 'Admin posts') {
            return self::URI . 'admin_posts';
        }

        if ($this->queriedContext === 'Work' && $this->workId !== '') {
            return self::URI . 'works/' . $this->workId;
        }

        return $this->authorName !== '' ? self::URI . 'users/' . rawurlencode($this->authorName) . '/works' : self::URI;
    }

    public function collectData(): void
    {
        $this->proxyProfile = $this->getProfile();

        if ($this->getInput('enable_bot') === true && $this->proxyProfile === 'trawl') {
            throwClientException('Enable bot is not compatible with the Trawl proxy: the scraper owns its browser fingerprint. Uncheck Enable bot or use Direct / Cloudflare WARP.');
        }

        match ($this->queriedContext) {
            'Author' => $this->collectAuthor(),
            'Work' => $this->collectWork(),
            'Admin posts' => $this->collectAdminPosts(),
            default => throwClientException('Unknown context.'),
        };
    }

    private function collectAuthor(): void
    {
        $author = $this->resolveAuthor();
        $this->authorName = $author;
        $query = trim((string) $this->getInput('query'));

        $works = $this->extractWorks($this->fetchPage($this->worksUrl($author, $query)));
        if ($works === []) {
            throwServerException('No works found. The author may be empty, private, or the search query matched nothing.');
        }

        foreach ($works as $work) {
            $this->items[] = $this->buildItem($work);
        }
    }

    private function collectWork(): void
    {
        $workId = $this->resolveWorkId();
        $this->workId = $workId;

        $dom = $this->fetchPage(self::URI . 'works/' . $workId . '/navigate');

        $heading = $dom->querySelector('h2.heading');
        if ($heading !== null) {
            $titleLink = $heading->querySelector('a[href*="/works/"]');
            $this->workTitle = $titleLink !== null ? strip_invisible_unicode(trim($titleLink->textContent ?? '')) : '';
            $authorLink = $heading->querySelector('a[rel="author"]');
            $this->authorName = $authorLink !== null ? strip_invisible_unicode(trim($authorLink->textContent ?? '')) : '';
        }

        $chapters = $this->extractChapters($dom);
        if ($chapters === []) {
            throwServerException('No chapters found. The work may be private, deleted, or the navigate page layout has changed.');
        }

        usort($chapters, static fn(array $a, array $b): int => [$b['timestamp'] ?? 0, $b['order']] <=> [$a['timestamp'] ?? 0, $a['order']]);

        foreach ($chapters as $chapter) {
            $item = [
                'title' => $chapter['title'],
                'uri' => $chapter['uri'],
                'uid' => $chapter['uri'],
                'content' => $this->readButton($chapter['uri']),
            ];
            if ($chapter['timestamp'] !== null) {
                $item['timestamp'] = $chapter['timestamp'];
            }
            if ($this->authorName !== '') {
                $item['author'] = $this->authorName;
            }

            $this->items[] = $item;
        }
    }

    private function collectAdminPosts(): void
    {
        $url = self::URI . 'admin_posts.rss';
        $headers = $this->requestHeaders();

        if ($this->proxyProfile === self::DEFAULT_PROXY) {
            $xmlString = getContents($url, $headers);
        } else {
            $xmlString = getProtectedContents($url, $this->proxyProfile, [
                'timeout' => $this->proxyTimeoutMs(),
                'cache_ttl' => self::CACHE_TIMEOUT,
                'headers' => $headers,
            ]);
        }

        if ($xmlString === '') {
            throwServerException('Empty admin posts feed.');
        }

        try {
            $feed = (new FeedParser())->parseFeed($xmlString);
        } catch (\Exception $e) {
            throwServerException('Failed to parse the admin posts feed: ' . $e->getMessage());
        }

        foreach ($feed['items'] as $item) {
            $entry = $this->buildAdminItem($item);
            if ($entry !== null) {
                $this->items[] = $entry;
            }
        }

        if ($this->items === []) {
            throwServerException('No admin posts found in the feed.');
        }
    }

    private function resolveAuthor(): string
    {
        $input = trim((string) $this->getInput('author'));
        if ($input === '') {
            throwClientException('Author name or profile URL is required.');
        }

        if (preg_match('#/users/([A-Za-z0-9_]+)#', $input, $match) === 1) {
            return $match[1];
        }

        if (preg_match('/^[A-Za-z0-9_]+$/', $input) === 1) {
            return $input;
        }

        throwClientException('Invalid author. Use a name like Blackmarch or a URL like https://archiveofourown.org/users/Blackmarch');
    }

    private function resolveWorkId(): string
    {
        $input = trim((string) $this->getInput('work'));
        if ($input === '') {
            throwClientException('Work ID or URL is required.');
        }

        if (preg_match('/^\d+$/', $input) === 1) {
            return $input;
        }

        if (preg_match('#/works/(\d+)#', $input, $match) === 1) {
            return $match[1];
        }

        throwClientException('Invalid work. Use an ID like 29834316 or a URL like https://archiveofourown.org/works/29834316');
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['direct', 'cf', 'trawl'], true) === true ? $profile : self::DEFAULT_PROXY;
    }

    /**
     * @return list<string>
     */
    private function requestHeaders(): array
    {
        return $this->getInput('enable_bot') === true ? self::HEADERS : [];
    }

    private function worksUrl(string $author, string $query): string
    {
        $params = [
            'commit' => 'Sort and Filter',
            'work_search' => [
                'sort_column' => 'revised_at',
                'other_tag_names' => '',
                'excluded_tag_names' => '',
                'crossover' => '',
                'complete' => '',
                'words_from' => '',
                'words_to' => '',
                'date_from' => '',
                'date_to' => '',
                'query' => $query,
                'language_id' => '',
            ],
            'user_id' => $author,
        ];

        return self::URI . 'works?' . http_build_query($params);
    }

    private function fetchPage(string $url): \Dom\HTMLDocument
    {
        return getProtectedSimpleHTMLDOM($url, $this->proxyProfile, [
            'timeout' => $this->proxyTimeoutMs(),
            'cache_ttl' => self::CACHE_TIMEOUT,
            'headers' => $this->requestHeaders(),
        ]);
    }

    private function remainingSeconds(): float
    {
        $deadline = FeedDeadline::deadline();
        if ($deadline === null) {
            return self::PROXY_TIMEOUT_MS / 1000.0;
        }

        return max(0.0, $deadline - microtime(true));
    }

    private function proxyTimeoutMs(): int
    {
        $budgetMs = (int) (($this->remainingSeconds() - self::FETCH_RESERVE_SECONDS) * 1000);

        return clamp($budgetMs, self::MIN_PROXY_TIMEOUT_MS, self::PROXY_TIMEOUT_MS);
    }

    /**
     * @return list<array{id: string, title: string, uri: string, author: string, timestamp: int|null, fandoms: list<string>, summary: string, symbols: string, stats: string}>
     */
    private function extractWorks(\Dom\HTMLDocument $dom): array
    {
        $works = [];

        foreach ($dom->querySelectorAll('ol.work.index.group li.work.blurb') as $li) {
            $work = $this->parseWork($li);
            if ($work !== null) {
                $works[] = $work;
            }
        }

        return $works;
    }

    /**
     * @return array{id: string, title: string, uri: string, author: string, timestamp: int|null, fandoms: list<string>, summary: string, symbols: string, stats: string}|null
     */
    private function parseWork(\Dom\Element $li): ?array
    {
        $titleLink = $li->querySelector('h4.heading a[href*="/works/"]');
        if ($titleLink === null) {
            return null;
        }

        $href = $titleLink->getAttribute('href') ?? '';
        if (preg_match('#/works/(\d+)#', $href, $match) !== 1) {
            return null;
        }

        $title = strip_invisible_unicode(trim($titleLink->textContent ?? ''));
        if ($title === '') {
            return null;
        }

        $authorNode = $li->querySelector('a[rel="author"]');
        $author = $authorNode !== null ? strip_invisible_unicode(trim($authorNode->textContent ?? '')) : '';

        $fandoms = [];
        foreach ($li->querySelectorAll('h5.fandoms a.tag') as $tag) {
            $value = strip_invisible_unicode(trim($tag->textContent ?? ''));
            if ($value !== '' && in_array($value, $fandoms, true) === false) {
                $fandoms[] = $value;
            }
        }

        return [
            'id' => $match[1],
            'title' => $title,
            'uri' => urljoin(self::URI, $href),
            'author' => $author,
            'timestamp' => $this->parseDatetime($li),
            'fandoms' => $fandoms,
            'summary' => $this->summaryHtml($li),
            'symbols' => $this->symbolsImage($li),
            'stats' => $this->statsLine($li),
        ];
    }

    private function parseDatetime(\Dom\Element $li): ?int
    {
        $node = $li->querySelector('p.datetime');
        $text = $node !== null ? trim($node->textContent ?? '') : '';
        if ($text === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!j M Y', $text, new \DateTimeZone('UTC'));

        return $date !== false ? $date->getTimestamp() : null;
    }

    private function summaryHtml(\Dom\Element $li): string
    {
        $node = $li->querySelector('blockquote.userstuff.summary');
        if ($node === null) {
            return '';
        }

        foreach ($node->querySelectorAll('a[href]') as $anchor) {
            $href = $anchor->getAttribute('href') ?? '';
            if ($href !== '') {
                $anchor->setAttribute('href', urljoin(self::URI, $href));
            }
        }

        return break_annoying_html_tags($node->innerHTML);
    }

    /**
     * @return list<array{title: string, uri: string, timestamp: int|null, order: int}>
     */
    private function extractChapters(\Dom\HTMLDocument $dom): array
    {
        $chapters = [];
        $order = 0;

        foreach ($dom->querySelectorAll('ol.chapter.index.group li') as $li) {
            $link = $li->querySelector('a[href*="/chapters/"]');
            if ($link === null) {
                continue;
            }

            $href = $link->getAttribute('href') ?? '';
            if (preg_match('#/works/\d+/chapters/(\d+)#', $href, $match) !== 1) {
                continue;
            }

            $title = strip_invisible_unicode(trim($link->textContent ?? ''));
            if ($title === '') {
                continue;
            }

            $order++;
            $chapters[] = [
                'title' => $title,
                'uri' => urljoin(self::URI, $href),
                'timestamp' => $this->parseChapterDate($li),
                'order' => $order,
            ];
        }

        return $chapters;
    }

    private function parseChapterDate(\Dom\Element $li): ?int
    {
        $text = trim($li->querySelector('span.datetime')->textContent ?? '');
        $text = trim($text, '() ');
        if ($text === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text, new \DateTimeZone('UTC'));

        return $date !== false ? $date->getTimestamp() : null;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>|null
     */
    private function buildAdminItem(array $item): ?array
    {
        $title = $item['title'] ?? '';
        $uri = $item['uri'] ?? '';
        if (is_string($title) === false || is_string($uri) === false || $title === '' || $uri === '') {
            return null;
        }

        $content = $item['content'] ?? '';
        $content = is_string($content) === true ? $this->cleanPostHtml($content, $uri) : '';

        $entry = [
            'title' => $title,
            'uri' => $uri,
            'uid' => $uri,
            'content' => $this->wrap($content),
        ];

        $timestamp = $item['timestamp'] ?? null;
        if (is_int($timestamp) === true) {
            $entry['timestamp'] = $timestamp;
        }

        $author = $item['author'] ?? '';
        if (is_string($author) === true && $author !== '') {
            $entry['author'] = $author;
        }

        return $entry;
    }

    private function cleanPostHtml(string $html, string $baseUrl): string
    {
        if (trim($html) === '') {
            return '';
        }

        $wrapper = parseHtmlFragment($html)?->querySelector('body')?->firstElementChild;
        if ($wrapper === null) {
            return break_annoying_html_tags($html);
        }

        foreach ($wrapper->querySelectorAll('img[src]') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src === '' || str_starts_with($src, 'data:') === true) {
                continue;
            }

            $img->setAttribute('src', $this->postImage(urljoin($baseUrl, $src)));
            $img->setAttribute('style', self::CSS['postimg']);
            $img->removeAttribute('align');
            $img->removeAttribute('width');
            $img->removeAttribute('height');
        }

        // The feed centres images via <p align="center"> / <center>; drop the legacy
        // centring on the wrapping blocks so images sit flush left even if a reader
        // strips inline styles.
        foreach ($wrapper->querySelectorAll('center') as $center) {
            $document = $center->ownerDocument;
            if ($document === null) {
                continue;
            }

            $children = [];
            foreach ($center->childNodes as $child) {
                $children[] = $child;
            }

            $block = $document->createElement('div');
            $block->append(...$children);
            $center->replaceWith($block);
        }

        foreach ($wrapper->querySelectorAll('[align], [xmlns]') as $node) {
            $node->removeAttribute('align');
            $node->removeAttribute('xmlns');
        }

        foreach ($wrapper->querySelectorAll('figure') as $figure) {
            $figure->setAttribute('style', self::CSS['figure']);
        }

        foreach ($wrapper->querySelectorAll('a[href]') as $anchor) {
            $href = $anchor->getAttribute('href') ?? '';
            if ($href !== '') {
                $anchor->setAttribute('href', urljoin($baseUrl, $href));
            }
        }

        return break_annoying_html_tags($wrapper->innerHTML);
    }

    private function postImage(string $url): string
    {
        $cacheKey = 'postimg_' . md5($url);
        $cached = $this->loadCacheValue($cacheKey);
        if (is_string($cached) === true && $cached !== '') {
            return $cached;
        }

        $binary = getProtectedBinary($url, $this->proxyProfile, [
            'cache_ttl' => self::MEDIA_CACHE_TTL,
            'timeout' => $this->proxyTimeoutMs(),
            'headers' => $this->requestHeaders(),
            'max_size' => media_embed_parse_size('8m'),
        ]);
        if ($binary === null) {
            return $url;
        }

        $resized = sanitize_image($binary['body'], self::POST_IMAGE_MAX_WIDTH);
        if ($resized === sanitize_image_placeholder()) {
            return $url;
        }

        $mime = 'image/webp';
        if ($resized === $binary['body']) {
            if (str_starts_with($binary['type'], 'image/') === false) {
                return $url;
            }
            $mime = $binary['type'];
        }

        $dataUri = 'data:' . $mime . ';base64,' . base64_encode($resized);
        $this->saveCacheValue($cacheKey, $dataUri, self::MEDIA_CACHE_TTL);

        return $dataUri;
    }

    private function symbolsImage(\Dom\Element $li): string
    {
        if ($this->getInput('hide_icons') === true) {
            return '';
        }

        $selectors = [
            'ul.required-tags span.rating',
            'ul.required-tags span.category',
            'ul.required-tags span.warnings',
            'ul.required-tags span.iswip',
        ];

        $variants = [];
        $titles = [];
        foreach ($selectors as $selector) {
            $span = $li->querySelector($selector);
            $variant = $span !== null ? $this->symbolVariant($span->getAttribute('class') ?? '') : null;
            $variants[] = $variant ?? '';
            if ($span !== null) {
                $title = trim($span->getAttribute('title') ?? '');
                if ($title !== '') {
                    $titles[] = $title;
                }
            }
        }

        if (implode('', $variants) === '' || $titles === []) {
            return '';
        }

        $cacheKey = 'symbols_' . md5(implode('|', $variants));
        $src = $this->loadCacheValue($cacheKey);
        if (is_string($src) === false || $src === '') {
            $src = $this->composeSymbols($variants);
            if ($src === '') {
                return '';
            }
            $this->saveCacheValue($cacheKey, $src, self::MEDIA_CACHE_TTL);
        }

        $title = implode(' • ', $titles);

        return '<img src="' . e($src) . '" alt="' . e($title) . '" title="' . e($title) . '" style="' . self::CSS['icons'] . '">';
    }

    /**
     * @param list<string> $variants
     */
    private function composeSymbols(array $variants): string
    {
        if (extension_loaded('gd') === false) {
            return '';
        }

        $cell = self::ICON_CELL;
        $canvas = imagecreatetruecolor($cell * 2, $cell * 2);
        if ($canvas === false) {
            return '';
        }

        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefill($canvas, 0, 0, $transparent);
        }

        $positions = [[0, 0], [1, 0], [0, 1], [1, 1]];
        $drawn = false;

        foreach ($variants as $i => $variant) {
            if ($variant === '') {
                continue;
            }

            $url = self::URI . self::ICON_PATH . $variant . '.png';
            $binary = getProtectedBinary($url, $this->proxyProfile, [
                'cache_ttl' => self::MEDIA_CACHE_TTL,
                'timeout' => $this->proxyTimeoutMs(),
                'headers' => $this->requestHeaders(),
            ]);
            if ($binary === null) {
                continue;
            }

            $icon = imagecreatefromstring($binary['body']);
            if ($icon === false) {
                continue;
            }

            [$x, $y] = $positions[$i];
            imagecopyresampled($canvas, $icon, $x * $cell, $y * $cell, 0, 0, $cell, $cell, imagesx($icon), imagesy($icon));
            $drawn = true;
        }

        if ($drawn === false) {
            return '';
        }

        ob_start();
        imagewebp($canvas, null, 90);
        $data = ob_get_clean();

        if (is_string($data) === false || $data === '') {
            return '';
        }

        return 'data:image/webp;base64,' . base64_encode($data);
    }

    private function symbolVariant(string $class): ?string
    {
        if (preg_match('/\b(rating-[a-z-]+|category-[a-z-]+|warning-[a-z-]+|complete-[a-z]+)\b/', $class, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    private function statsLine(\Dom\Element $li): string
    {
        $dl = $li->querySelector('dl.stats');
        if ($dl === null) {
            return '';
        }

        $parts = [];
        foreach ($dl->querySelectorAll('dt') as $dt) {
            $dd = $dt->nextElementSibling;
            if ($dd === null || $dd->localName !== 'dd') {
                continue;
            }

            $label = rtrim(trim($dt->textContent ?? ''), ':');
            $value = trim($dd->textContent ?? '');
            if ($label === '' || $value === '') {
                continue;
            }

            $parts[] = e($label) . ': ' . e($value);
        }

        if ($parts === []) {
            return '';
        }

        return '<p style="' . self::CSS['stats'] . '">' . implode(' • ', $parts) . '</p>';
    }

    /**
     * @param array{id: string, title: string, uri: string, author: string, timestamp: int|null, fandoms: list<string>, summary: string, symbols: string, stats: string} $work
     * @return array<string, mixed>
     */
    private function buildItem(array $work): array
    {
        $parts = [];
        if ($work['symbols'] !== '') {
            $parts[] = $work['symbols'];
        }
        if ($work['summary'] !== '') {
            $parts[] = '<div style="' . self::CSS['summary'] . '">' . $work['summary'] . '</div>';
        }
        if ($work['stats'] !== '') {
            $parts[] = $work['stats'];
        }
        $parts[] = $this->readButton($work['uri']);

        $content = $this->wrap(implode('', $parts));

        $item = [
            'title' => $work['title'],
            'uri' => $work['uri'],
            'uid' => $work['uri'],
            'content' => $content,
        ];
        if ($work['author'] !== '') {
            $item['author'] = $work['author'];
        }
        if ($work['timestamp'] !== null) {
            $item['timestamp'] = $work['timestamp'];
        }
        if ($work['fandoms'] !== []) {
            $item['categories'] = $work['fandoms'];
        }

        return $item;
    }

    private function readButton(string $uri): string
    {
        return $this->wrap('<p style="' . self::CSS['read'] . '"><a href="' . e($uri) . '" style="' . self::CSS['button'] . '">Read</a></p>');
    }

    private function wrap(string $html): string
    {
        return '<div style="' . self::CSS['wrapper'] . '">' . $html . '</div>';
    }
}
