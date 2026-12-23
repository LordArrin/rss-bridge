<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function matches_keyword_rules;
use function media_embed_parse_size;
use function sanitize_image;
use function sanitize_image_placeholder;
use function strip_invisible_unicode;
use function urljoin;

final class SearchFloorBridge extends BridgeAbstract
{
    public const NAME = 'SearchFloor';
    public const URI = 'https://searchfloor.org';
    public const DESCRIPTION = 'Returns updates to all books by an author, a single book by ID, or shared Boosty posts by an author. Full post text requires a session cookie (see configuration)';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    public const CONFIGURATION = [
        'session' => [
            'required' => false,
        ],
    ];

    private const int DEFAULT_LIMIT = 5;
    private const int BOOSTY_CACHE_TTL = 86400;
    private const int COVER_CACHE_TTL = 604800;
    private const int COVER_MAX_WIDTH = 500;
    private const int MAX_BOOSTY_PAGES = 3;
    private const int MAX_BOOSTY_LIMIT = 50;
    private const int MAX_INLINE_FILE_BYTES = 1048576;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string SITE_TIMEZONE = 'Europe/Moscow';

    /**
     * Inline styles for attachment cards and covers. Feed readers strip <style>
     * blocks and class attributes, so styles have to be inlined.
     */
    private const array CSS = [
        'filename' => 'font-weight:bold;margin:0 0 4px 0',
        'button'   => 'display:inline-block;padding:8px 16px;background:#0d6efd;color:#ffffff;text-decoration:none;border-radius:4px;margin-top:8px',
        'cover'    => 'max-width:100%;height:auto;border-radius:5px',
    ];

    public const PARAMETERS = [
        'Author' => [
            'author' => [
                'name' => 'Author',
                'required' => true,
                'exampleValue' => 'Boroda',
            ],
            'limit' => [
                'name' => 'Number of books in feed',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
            ],
        ],
        'Work' => [
            'book_id' => [
                'name' => 'Book ID',
                'required' => true,
                'type' => 'number',
                'exampleValue' => 14144,
            ],
        ],
        'Boosty Shared' => [
            'boosty_author' => [
                'name' => 'Boosty author',
                'required' => true,
                'exampleValue' => 'sedrik-rakot',
                'title' => 'Author nickname or link like https://searchfloor.org/shared/sedrik-rakot',
            ],
            'limit' => [
                'name' => 'Number of posts in feed',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
            ],
            'full_content' => [
                'name' => 'Try to fetch full chapter content',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Download the full text (requires the session cookie in /config/.bridges under [SearchFloorBridge] session). Without a session cookie only the public preview fragment is included',
            ],
            'include_keywords' => [
                'name' => 'Include keywords',
                'type' => 'text',
                'exampleValue' => 'Нальфейн*, Глава*',
                'title' => 'Comma-separated rules matched against title + preview. A post is kept only if it matches (or if empty). * is a wildcard, + joins parts with AND, leading - excludes. Case-insensitive',
            ],
            'exclude_keywords' => [
                'name' => 'Exclude keywords',
                'type' => 'text',
                'exampleValue' => '*Восход*, *опрос*',
                'title' => 'Comma-separated rules matched against title + preview. A post is dropped if it matches. Empty keeps everything',
            ],
        ],
        'global' => [
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'defaultValue' => 'trawl',
                'values' => [
                    'FlareSolverr' => 'flaresolverr',
                    'Trawl' => 'trawl',
                    'Cloudflare WARP' => 'cf',
                    'Direct (no proxy)' => 'direct',
                ],
                'title' => 'Server-side profile used to bypass Cloudflare. To use them, you first need to set them up.',
            ],
        ],
    ];

    /** @var array{id: int, title: string, author: string, uri: string, date: int|null}|null */
    private ?array $workBook = null;

    public function getIcon(): string
    {
        return self::URI . '/static/apple-touch-icon.png';
    }

    public function getName(): string
    {
        if ($this->queriedContext === 'Author') {
            $author = trim((string) $this->getInput('author'));
            return $author !== '' ? $author : self::NAME;
        }

        if ($this->queriedContext === 'Work') {
            if ($this->workBook !== null) {
                $suffix = $this->workBook['author'] !== '' ? ' - ' . $this->workBook['author'] : '';
                return $this->workBook['title'] . $suffix;
            }

            $bookId = (int) $this->getInput('book_id');
            return $bookId > 0 ? self::NAME . ' #' . $bookId : self::NAME;
        }

        if ($this->queriedContext === 'Boosty Shared') {
            $slug = $this->getBoostySlug();
            if ($slug === '') {
                return self::NAME;
            }

            $cached = $this->loadCacheValue('boosty_name_' . $slug);
            $name = is_string($cached) === true && $cached !== '' ? $cached : $slug;

            return $name . ' (Boosty)';
        }

        return self::NAME;
    }

    public function getURI(): string
    {
        if ($this->queriedContext === 'Author') {
            $author = trim((string) $this->getInput('author'));
            return $author !== '' ? self::URI . '/a/' . rawurlencode($author) : self::URI;
        }

        if ($this->queriedContext === 'Work') {
            return self::URI . '/b/' . (int) $this->getInput('book_id');
        }

        if ($this->queriedContext === 'Boosty Shared') {
            $slug = $this->getBoostySlug();
            return $slug !== '' ? self::URI . '/shared/' . rawurlencode($slug) : self::URI;
        }

        return self::URI;
    }

    public function collectData(): void
    {
        match ($this->queriedContext) {
            'Author' => $this->collectAuthor(),
            'Work' => $this->collectWork(),
            'Boosty Shared' => $this->collectBoostyShared(),
            default => throwClientException('Unknown context.'),
        };
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['flaresolverr', 'trawl', 'cf', 'direct'], true) === true ? $profile : 'direct';
    }

    private function sessionCookie(): string
    {
        $value = $this->getOption('session');
        $value = is_string($value) === true ? trim($value) : '';
        if ($value === '') {
            return '';
        }

        return str_contains($value, '=') === true ? $value : 'session=' . $value;
    }

    /**
     * @return list<string>
     */
    private function cookieHeaders(): array
    {
        $cookie = $this->sessionCookie();
        return $cookie !== '' ? ['Cookie: ' . $cookie] : [];
    }

    private function fetchDom(string $url, int $cacheTtl = self::CACHE_TIMEOUT): \Dom\HTMLDocument
    {
        return getProtectedSimpleHTMLDOM($url, $this->getProfile(), [
            'headers' => $this->cookieHeaders(),
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => $cacheTtl,
        ]);
    }

    private function fetchHtml(string $url, int $cacheTtl = self::CACHE_TIMEOUT): string
    {
        return getProtectedContents($url, $this->getProfile(), [
            'headers' => $this->cookieHeaders(),
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => $cacheTtl,
        ]);
    }

    private function pause(): void
    {
        usleep(random_int(700000, 1800000));
    }

    private function collectAuthor(): void
    {
        $author = trim((string) $this->getInput('author'));
        $limit = max(1, (int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT));

        $books = $this->extractBooks($this->fetchDom($this->getURI()));
        if ($books === []) {
            throwServerException('No books found on the author page.');
        }

        usort($books, static fn(array $a, array $b): int => ($b['date'] ?? 0) <=> ($a['date'] ?? 0));

        foreach (array_slice($books, 0, $limit) as $book) {
            $this->items[] = $this->buildItem($book, $author);
        }
    }

    private function collectWork(): void
    {
        $bookId = (int) $this->getInput('book_id');
        if ($bookId <= 0) {
            throwClientException('Invalid book ID.');
        }

        $book = $this->extractBookFromPage($this->fetchDom(self::URI . '/b/' . $bookId), $bookId);
        if ($book === null) {
            throwServerException('Failed to extract book data from the book page.');
        }

        $this->workBook = $book;
        $this->items[] = $this->buildItem($book, $book['author']);
    }

    /**
     * @return list<array{id: int, title: string, author: string, uri: string, date: int|null}>
     */
    private function extractBooks(\Dom\HTMLDocument $html): array
    {
        $books = [];

        foreach ($html->querySelectorAll('div.series-item') as $node) {
            $linkNode = $node->querySelector('p.mb-0.fw-medium a');
            if ($linkNode === null) {
                continue;
            }

            $href = $linkNode->getAttribute('href') ?? '';
            if (preg_match('#/b/(\d+)#', $href, $match) !== 1) {
                continue;
            }

            $title = strip_invisible_unicode(trim($linkNode->textContent ?? ''));
            if ($title === '') {
                continue;
            }

            $dateNode = $node->querySelector('span.date[data-date]');

            $books[] = [
                'id' => (int) $match[1],
                'title' => $title,
                'author' => '',
                'uri' => urljoin(self::URI, $href),
                'date' => $dateNode !== null ? $this->parseSiteDate($dateNode->getAttribute('data-date') ?? '') : null,
            ];
        }

        return $books;
    }

    /**
     * @return array{id: int, title: string, author: string, uri: string, date: int|null}|null
     */
    private function extractBookFromPage(\Dom\HTMLDocument $html, int $bookId): ?array
    {
        $titleNode = $html->querySelector('title');
        if ($titleNode === null) {
            return null;
        }

        $rawTitle = trim($titleNode->textContent ?? '');
        if ($rawTitle === '') {
            return null;
        }

        $separator = mb_strrpos($rawTitle, ' / ');
        $title = $separator !== false ? trim(mb_substr($rawTitle, 0, $separator)) : $rawTitle;
        $author = $separator !== false ? trim(mb_substr($rawTitle, $separator + 3)) : '';
        if ($title === '') {
            return null;
        }

        $dateNode = $html->querySelector('span.badge.date[data-date]');

        return [
            'id' => $bookId,
            'title' => $title,
            'author' => $author,
            'uri' => self::URI . '/b/' . $bookId,
            'date' => $dateNode !== null ? $this->parseSiteDate($dateNode->getAttribute('data-date') ?? '') : null,
        ];
    }

    /**
     * @return array{description: string, chapter: string}
     */
    private function fetchBookMeta(int $bookId): array
    {
        $cacheKey = 'book_meta_' . $bookId;
        $cached = $this->loadCacheValue($cacheKey);
        if (is_array($cached) === true && isset($cached['description'], $cached['chapter']) === true && is_string($cached['description']) === true && is_string($cached['chapter']) === true) {
            return ['description' => $cached['description'], 'chapter' => $cached['chapter']];
        }

        $empty = ['description' => '', 'chapter' => ''];

        try {
            $html = $this->fetchHtml(self::URI . '/b/' . $bookId);
        } catch (\HttpException) {
            return $empty;
        }

        if ($html === '') {
            return $empty;
        }

        $dom = parseHtmlDocument($html);
        $metaNode = $dom->querySelector('meta[name="description"]');
        $meta = [
            'description' => $metaNode !== null ? trim($metaNode->getAttribute('content') ?? '') : '',
            'chapter' => $this->findChapter($dom),
        ];

        $this->saveCacheValue($cacheKey, $meta, self::CACHE_TIMEOUT);

        return $meta;
    }

    private function findChapter(\Dom\HTMLDocument $html): string
    {
        $node = $html->querySelector('[data-bs-title="Последняя глава"]') ?? $html->querySelector('.alert-warning');

        return $node !== null ? trim($node->textContent ?? '') : '';
    }

    /**
     * @param array{id: int, title: string, author: string, uri: string, date: int|null} $book
     * @return array<string, mixed>
     */
    private function buildItem(array $book, string $author): array
    {
        $meta = $this->fetchBookMeta($book['id']);
        $coverUri = $this->fetchCoverDataUri($book['id']);

        $item = [
            'uri' => $book['uri'],
            'title' => $this->buildItemTitle($book['title'], $meta['chapter']),
            'author' => $author,
            'content' => $this->buildItemContent($book['title'], $meta['description'], self::URI . '/book-reader/' . $book['id'], $coverUri),
        ];
        if ($book['date'] !== null) {
            $item['timestamp'] = $book['date'];
        }

        return $item;
    }

    private function fetchCoverDataUri(int $bookId): string
    {
        $url = self::URI . '/cover/' . $bookId;
        $cacheKey = 'cover_' . $bookId;

        $cached = $this->loadCacheValue($cacheKey);
        if (is_string($cached) === true && $cached !== '') {
            return $cached;
        }

        $binary = getProtectedBinary($url, $this->getProfile(), [
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => self::COVER_CACHE_TTL,
            'max_size' => media_embed_parse_size('2m'),
        ]);
        if ($binary === null) {
            return $url;
        }

        $resized = sanitize_image($binary['body'], self::COVER_MAX_WIDTH);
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
        $this->saveCacheValue($cacheKey, $dataUri, self::COVER_CACHE_TTL);

        return $dataUri;
    }

    private function buildItemTitle(string $bookTitle, string $chapter): string
    {
        $prefix = $chapter !== '' ? $chapter : 'New chapter';
        return $prefix . ' - ' . $bookTitle;
    }

    private function buildItemContent(string $bookTitle, string $description, string $readerLink, string $coverUri): string
    {
        $parts = [];

        if ($coverUri !== '') {
            $parts[] = sprintf('<img src="%s" alt="%s" style="%s" />', e($coverUri), e($bookTitle), self::CSS['cover']);
        }
        if ($description !== '') {
            $parts[] = '<p>' . e($description) . '</p>';
        }
        $parts[] = sprintf('<p><a href="%s" style="%s">Read online</a></p>', e($readerLink), self::CSS['button']);

        return implode(' ', $parts);
    }

    private function collectBoostyShared(): void
    {
        $slug = $this->getBoostySlug();
        if ($slug === '') {
            throwClientException('Invalid Boosty author: use a nickname or a https://searchfloor.org/shared/... link.');
        }

        $limit = clamp((int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT), 1, self::MAX_BOOSTY_LIMIT);
        $fullContent = (bool) $this->getInput('full_content');
        $include = trim((string) $this->getInput('include_keywords'));
        $exclude = trim((string) $this->getInput('exclude_keywords'));
        $session = $this->sessionCookie();

        if ($fullContent === true && $session === '') {
            $this->logger?->warning('SearchFloor: full_content requested but no session cookie configured; falling back to the public preview. Set [SearchFloorBridge] session in /config/.bridges.');
        }

        $baseUri = self::URI . '/shared/' . rawurlencode($slug);
        $dom = $this->fetchDom($baseUri);
        $authorName = $this->extractBoostyAuthorName($dom, $slug);

        $posts = $this->paginateBoostyPosts($dom, $baseUri, $limit, $include, $exclude);
        if ($posts === []) {
            throwServerException('No Boosty posts found for this author. Check the nickname and the include/exclude keywords.');
        }

        usort($posts, static fn(array $a, array $b): int => ($b['date'] ?? 0) <=> ($a['date'] ?? 0));

        $firstFull = true;
        foreach (array_slice($posts, 0, $limit) as $post) {
            $content = '<p><a href="' . e($post['uri']) . '">Read on SearchFloor</a></p>';
            if ($fullContent === true) {
                if ($firstFull === false) {
                    $this->pause();
                }
                $firstFull = false;

                $full = $this->fetchBoostyPostContent($post['uri'], $session);
                if ($full !== '') {
                    $content = $full;
                }
                if ($session === '') {
                    $content = '<p><em>Full text requires the session cookie in /config/.bridges ([SearchFloorBridge] session). Showing public preview.</em></p>' . $content;
                }
            }

            $item = [
                'uri' => $post['uri'],
                'title' => $post['title'],
                'author' => $authorName,
                'uid' => 'boosty-' . $post['id'],
                'categories' => $post['tags'],
                'content' => $content,
            ];
            if ($post['date'] !== null) {
                $item['timestamp'] = $post['date'];
            }

            $this->items[] = $item;
        }
    }

    private function extractBoostyAuthorName(\Dom\HTMLDocument $dom, string $slug): string
    {
        $heading = $dom->querySelector('h1');
        $authorName = $heading !== null ? trim($heading->textContent ?? '') : '';
        if ($authorName !== '') {
            $this->saveCacheValue('boosty_name_' . $slug, $authorName, self::BOOSTY_CACHE_TTL);
        }

        return $authorName !== '' ? $authorName : $slug;
    }

    /**
     * @return list<array{id: int, title: string, uri: string, date: int|null, tags: list<string>, preview: string}>
     */
    private function paginateBoostyPosts(\Dom\HTMLDocument $initialDom, string $baseUri, int $limit, string $include, string $exclude): array
    {
        $posts = [];
        $seenIds = [];
        $seenTitles = [];
        $dom = $initialDom;
        $page = 1;

        for ($i = 0; $i < self::MAX_BOOSTY_PAGES; $i++) {
            $batch = $this->extractBoostyPosts($dom);
            if ($batch === []) {
                break;
            }

            $added = 0;
            foreach ($batch as $post) {
                if (isset($seenIds[$post['id']]) === true) {
                    continue;
                }

                $seenIds[$post['id']] = true;
                $added++;

                $titleKey = $this->normalizeTitle($post['title']);
                if ($titleKey !== '' && isset($seenTitles[$titleKey]) === true) {
                    continue;
                }
                if ($titleKey !== '') {
                    $seenTitles[$titleKey] = true;
                }

                $haystack = trim($post['title'] . ' ' . $post['preview']);
                if ($include !== '' && matches_keyword_rules($haystack, $include) === false) {
                    continue;
                }
                if ($exclude !== '' && matches_keyword_rules($haystack, $exclude) === true) {
                    continue;
                }

                $posts[] = $post;
            }

            if ($added === 0 || count($posts) >= $limit) {
                break;
            }

            $nextPage = $this->getNextBoostyPage($dom, $page);
            if ($nextPage === null) {
                break;
            }

            $this->pause();
            $fragment = $this->fetchBoostyPageFragment($baseUri, $nextPage);
            if ($fragment === null) {
                break;
            }

            $dom = $fragment;
            $page = $nextPage;
        }

        return $posts;
    }

    /**
     * @return list<array{id: int, title: string, uri: string, date: int|null, tags: list<string>, preview: string}>
     */
    private function extractBoostyPosts(\Dom\HTMLDocument $dom): array
    {
        $posts = [];

        foreach ($dom->querySelectorAll('article.shared-post-card') as $card) {
            $linkNode = $card->querySelector('a.shared-post-title');
            if ($linkNode === null) {
                continue;
            }

            $href = $linkNode->getAttribute('href') ?? '';
            if (preg_match('#/shared/item/(\d+)#', $href, $match) !== 1) {
                continue;
            }

            $title = strip_invisible_unicode(trim($linkNode->textContent ?? ''));
            if ($title === '') {
                continue;
            }

            $previewNode = $card->querySelector('p.text-body-secondary');
            $preview = $previewNode !== null ? strip_invisible_unicode(trim($previewNode->textContent ?? '')) : '';

            $dateNode = $card->querySelector('.date[data-date]');
            $date = $dateNode !== null ? $this->parseSiteDate($dateNode->getAttribute('data-date') ?? '') : null;

            $sourceNode = $card->querySelector('.badge:not(.shared-format-badge)');
            $source = $sourceNode !== null ? trim($sourceNode->textContent ?? '') : '';
            $tags = $source !== '' ? [$source] : [];

            $posts[] = [
                'id' => (int) $match[1],
                'title' => $title,
                'uri' => self::URI . '/shared/item/' . $match[1],
                'date' => $date,
                'tags' => $tags,
                'preview' => $preview,
            ];
        }

        return $posts;
    }

    private function getNextBoostyPage(\Dom\HTMLDocument $dom, int $currentPage): ?int
    {
        foreach ($dom->querySelectorAll('a[href*="page="]') as $link) {
            $href = $link->getAttribute('href') ?? '';
            if (preg_match('/[?&]page=(\d+)/', $href, $match) !== 1) {
                continue;
            }

            $next = (int) $match[1];
            if ($next > $currentPage) {
                return $next;
            }
        }

        return null;
    }

    private function fetchBoostyPageFragment(string $baseUri, int $page): ?\Dom\HTMLDocument
    {
        try {
            $html = $this->fetchHtml($baseUri . '?page=' . $page);
        } catch (\HttpException) {
            return null;
        }

        return trim($html) !== '' ? parseHtmlDocument($html) : null;
    }

    private function getBoostySlug(): string
    {
        $input = trim((string) $this->getInput('boosty_author'));
        if ($input === '') {
            return '';
        }

        if (str_contains($input, '/') === true) {
            return preg_match('#(?:^|/)(?:shared|boosty)/([A-Za-z0-9_.-]+)#', $input, $match) === 1 ? $match[1] : '';
        }

        return preg_match('/^[A-Za-z0-9_.-]+$/', $input) === 1 ? $input : '';
    }

    private function normalizeTitle(string $title): string
    {
        $lower = mb_strtolower($title, 'UTF-8');
        $clean = preg_replace('/[^\p{L}\p{N}]+/u', '', $lower);
        return is_string($clean) === true ? $clean : $lower;
    }

    private function parseSiteDate(string $value): ?int
    {
        if ($value === '') {
            return null;
        }

        foreach (['!Y-m-d H:i:s', '!Y-m-d H:i'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone(self::SITE_TIMEZONE));
            if ($parsed !== false) {
                return $parsed->getTimestamp();
            }
        }

        return null;
    }

    private function fetchBoostyPostContent(string $postUri, string $session): string
    {
        $cacheKey = 'boosty_post_' . md5($postUri . ($session !== '' ? '|full' : '|preview'));
        $cached = $this->loadCacheValue($cacheKey);
        if (is_string($cached) === true && $cached !== '') {
            return $cached;
        }

        try {
            $html = $this->fetchHtml($postUri, self::BOOSTY_CACHE_TTL);
        } catch (\HttpException) {
            return '';
        }

        if ($html === '') {
            return '';
        }

        $dom = parseHtmlDocument($html);
        $content = '';

        if ($session !== '') {
            $files = $this->extractSharedFiles($dom, $postUri);
            usort($files, static function (array $a, array $b): int {
                $rank = ['FB2' => 0, 'DOCX' => 1, 'DOC' => 1, 'EPUB' => 2];
                return ($rank[$a['ext']] ?? 3) <=> ($rank[$b['ext']] ?? 3);
            });

            $downloadCandidate = null;
            foreach ($files as $file) {
                if ($file['downloadUrl'] === '') {
                    continue;
                }

                if ($file['bytes'] !== null && $file['bytes'] >= self::MAX_INLINE_FILE_BYTES) {
                    $downloadCandidate ??= $file;
                    continue;
                }

                $this->pause();
                try {
                    $raw = $this->fetchHtml($file['downloadUrl'], self::BOOSTY_CACHE_TTL);
                } catch (\HttpException) {
                    $raw = '';
                }

                if ($raw !== '' && strlen($raw) >= self::MAX_INLINE_FILE_BYTES) {
                    if ($downloadCandidate === null) {
                        $file['size'] = $file['size'] !== '' ? $file['size'] : number_format(strlen($raw) / 1048576, 1, '.', '') . ' МБ';
                        $downloadCandidate = $file;
                    }
                    continue;
                }

                if ($raw !== '') {
                    $parsed = $this->parseChapterFile($raw);
                    if ($parsed !== '') {
                        $content = $parsed;
                        break;
                    }
                }
            }

            if ($content === '' && $downloadCandidate !== null) {
                $content = $this->buildAttachmentLink(
                    $downloadCandidate['name'],
                    $downloadCandidate['size'],
                    $downloadCandidate['downloadUrl'],
                    $downloadCandidate['preview']
                );
            }
        }

        if ($content === '') {
            $content = $this->extractPreviewContent($dom, $postUri);
        }

        if ($content !== '') {
            $this->saveCacheValue($cacheKey, $content, self::BOOSTY_CACHE_TTL);
        }

        return $content;
    }

    /**
     * @return list<array{ext: string, name: string, size: string, bytes: int|null, downloadUrl: string, preview: string}>
     */
    private function extractSharedFiles(\Dom\HTMLDocument $dom, string $postUri): array
    {
        $files = [];

        foreach ($dom->querySelectorAll('.shared-file-item') as $item) {
            $card = $item->querySelector('a.shared-file-card');
            $name = strip_invisible_unicode(trim($card?->querySelector('.shared-file-name')->textContent ?? ''));
            $ext = mb_strtoupper(trim($card?->querySelector('.shared-file-ext')->textContent ?? ''), 'UTF-8');
            $size = trim($card?->querySelector('.shared-file-size')->textContent ?? '');
            $dlHref = $item->querySelector('a.shared-file-dl')?->getAttribute('href') ?? '';

            $preview = '';
            $previewNode = $item->querySelector('.shared-file-preview-body');
            if ($previewNode !== null) {
                $this->makeUrlsAbsolute($previewNode, $postUri);
                $preview = break_annoying_html_tags($previewNode->innerHTML);
            }

            $files[] = [
                'ext' => $ext,
                'name' => $name !== '' ? $name : 'Файл',
                'size' => $size,
                'bytes' => $this->parseSizeBytes($size),
                'downloadUrl' => $dlHref !== '' ? urljoin($postUri, $dlHref) : '',
                'preview' => $preview,
            ];
        }

        return $files;
    }

    private function parseSizeBytes(string $label): ?int
    {
        $label = trim($label);
        if ($label === '') {
            return null;
        }

        if (preg_match('/(\d+(?:[.,]\d+)?)\s*(ГБ|МБ|КБ|Б|GB|MB|KB|B)\b/iu', $label, $match) !== 1) {
            return null;
        }

        $suffix = match (mb_strtoupper($match[2], 'UTF-8')) {
            'КБ', 'KB' => 'k',
            'МБ', 'MB' => 'm',
            'ГБ', 'GB' => 'g',
            default => '',
        };

        return media_embed_parse_size(str_replace(',', '.', $match[1]) . $suffix);
    }

    private function buildAttachmentLink(string $name, string $size, string $url, string $preview = ''): string
    {
        $parts = [];
        $parts[] = sprintf('<p style="%s">%s</p>', self::CSS['filename'], e($name));

        if ($preview !== '') {
            $parts[] = $preview;
        }

        $label = $size !== '' ? 'Скачать (' . $size . ')' : 'Скачать';
        $parts[] = sprintf('<p><a href="%s" style="%s">%s</a></p>', e($url), self::CSS['button'], e($label));

        return implode('', $parts);
    }

    private function parseChapterFile(string $data): string
    {
        $trimmed = ltrim($data);
        if (str_starts_with($trimmed, '<?xml') === true || str_contains($data, '<FictionBook') === true) {
            return $this->parseFb2($data);
        }

        if (str_starts_with($data, 'PK') === true && class_exists('ZipArchive') === true) {
            return $this->parseDocx($data);
        }

        return '';
    }

    private function parseFb2(string $data): string
    {
        try {
            $doc = \Dom\XMLDocument::createFromString($data, LIBXML_NOERROR | LIBXML_NOWARNING);
        } catch (\Throwable) {
            return '';
        }

        $html = '';
        foreach ($doc->querySelectorAll('body') as $body) {
            foreach ($body->querySelectorAll('p, empty-line, subtitle, v') as $node) {
                $name = $node->localName;
                if ($name === 'empty-line') {
                    $html .= '<br>';
                    continue;
                }

                $text = trim($node->textContent ?? '');
                if ($text === '') {
                    continue;
                }

                if ($name === 'subtitle') {
                    $html .= '<p><strong>' . e($text) . '</strong></p>';
                    continue;
                }

                $html .= '<p>' . e($text) . '</p>';
            }
        }

        return $html;
    }

    private function parseDocx(string $data): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'searchfloor_');
        if ($tmp === false) {
            return '';
        }

        file_put_contents($tmp, $data);
        $zip = new \ZipArchive();
        $opened = $zip->open($tmp);
        $xml = $opened === true ? $zip->getFromName('word/document.xml') : false;
        $zip->close();
        unlink($tmp);

        if (is_string($xml) === false || $xml === '') {
            return '';
        }

        try {
            $doc = \Dom\XMLDocument::createFromString($xml, LIBXML_NOERROR | LIBXML_NOWARNING);
        } catch (\Throwable) {
            return '';
        }

        $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $html = '';
        foreach ($doc->getElementsByTagNameNS($ns, 'p') as $p) {
            $text = '';
            foreach ($p->getElementsByTagNameNS($ns, 't') as $t) {
                $text .= $t->textContent ?? '';
            }
            $text = trim($text);
            if ($text !== '') {
                $html .= '<p>' . e($text) . '</p>';
            }
        }

        return $html;
    }

    private function extractPreviewContent(\Dom\HTMLDocument $dom, string $baseUrl): string
    {
        $content = '';
        $seen = [];

        foreach ($dom->querySelectorAll('.shared-file-preview-body') as $preview) {
            $text = trim($preview->textContent ?? '');
            if ($text === '' || isset($seen[$text]) === true) {
                continue;
            }
            $seen[$text] = true;

            $this->makeUrlsAbsolute($preview, $baseUrl);
            $content .= break_annoying_html_tags($preview->innerHTML);
        }

        if ($content === '') {
            $node = $dom->querySelector('#postContent');
            if ($node !== null) {
                $this->makeUrlsAbsolute($node, $baseUrl);
                $content = break_annoying_html_tags($node->innerHTML);
            }
        }

        return $content;
    }

    private function makeUrlsAbsolute(\Dom\Element $node, string $baseUrl): void
    {
        foreach ($node->querySelectorAll('img[src]') as $img) {
            $src = $img->getAttribute('src') ?? '';
            if ($src !== '' && str_starts_with($src, 'data:') === false) {
                $img->setAttribute('src', urljoin($baseUrl, $src));
            }
        }

        foreach ($node->querySelectorAll('a[href]') as $anchor) {
            $href = $anchor->getAttribute('href') ?? '';
            if ($href !== '') {
                $anchor->setAttribute('href', urljoin($baseUrl, $href));
            }
        }
    }
}
