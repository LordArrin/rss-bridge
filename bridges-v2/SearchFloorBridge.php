<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function matches_keyword_rules;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function strip_invisible_unicode;
use function urljoin;

final class SearchFloorBridge extends BridgeAbstract
{
    public const NAME = 'SearchFloor';
    public const URI = 'https://searchfloor.org';
    public const DESCRIPTION = 'Returns updates to all books by an author, a single book by ID, or shared Boosty posts by an author';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const int DEFAULT_LIMIT = 5;
    private const int BOOSTY_CACHE_TTL = 86400;
    private const int COVER_CACHE_TTL = 604800;
    private const int MAX_BOOSTY_PAGES = 10;
    private const int MAX_BOOSTY_LIMIT = 50;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string SITE_TIMEZONE = 'Europe/Moscow';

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
                'title' => 'Author nickname or link like https://searchfloor.org/boosty/sedrik-rakot',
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
                'title' => 'Download the full post text into the feed; by default only a link to the post is included',
            ],
            'filter' => [
                'name' => 'Title filter',
                'type' => 'text',
                'exampleValue' => 'Нальфейн*, -*Восход*',
                'title' => 'Comma-separated rules: * is a wildcard, a leading - excludes, + joins parts with AND, \\ escapes special characters. Without * a part matches as a substring, case-insensitive',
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
            return $slug !== '' ? self::URI . '/boosty/' . rawurlencode($slug) : self::URI;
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

    private function fetchDom(string $url, int $cacheTtl = self::CACHE_TIMEOUT): \Dom\HTMLDocument
    {
        return getProtectedSimpleHTMLDOM($url, $this->getProfile(), [
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => $cacheTtl,
        ]);
    }

    private function fetchHtml(string $url, int $cacheTtl = self::CACHE_TIMEOUT): string
    {
        return getProtectedContents($url, $this->getProfile(), [
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => $cacheTtl,
        ]);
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

    private function collectBoostyShared(): void
    {
        $slug = $this->getBoostySlug();
        if ($slug === '') {
            throwClientException('Invalid Boosty author: use a nickname or a https://searchfloor.org/boosty/... link.');
        }

        $limit = min(self::MAX_BOOSTY_LIMIT, max(1, (int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT)));
        $fullContent = (bool) $this->getInput('full_content');
        $filter = trim((string) $this->getInput('filter'));

        $baseUri = self::URI . '/boosty/' . rawurlencode($slug);
        $dom = $this->fetchDom($baseUri);
        $authorName = $this->extractBoostyAuthorName($dom, $slug);

        $posts = $this->paginateBoostyPosts($dom, $baseUri, $limit, $filter);
        if ($posts === []) {
            throwServerException('No Boosty posts found for this author. Check the nickname and the title filter.');
        }

        usort($posts, static fn(array $a, array $b): int => ($b['date'] ?? 0) <=> ($a['date'] ?? 0));

        foreach (array_slice($posts, 0, $limit) as $post) {
            $content = '<p><a href="' . e($post['uri']) . '">Read on SearchFloor</a></p>';
            if ($fullContent === true) {
                $full = $this->fetchBoostyPostContent($post['uri']);
                if ($full !== '') {
                    $content = $full;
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
     * @return list<array{id: int, title: string, uri: string, date: int|null, tags: list<string>}>
     */
    private function paginateBoostyPosts(\Dom\HTMLDocument $initialDom, string $baseUri, int $limit, string $filter): array
    {
        $posts = [];
        $seen = [];
        $dom = $initialDom;
        $page = 1;

        for ($i = 0; $i < self::MAX_BOOSTY_PAGES; $i++) {
            $batch = $this->extractBoostyPosts($dom);
            if ($batch === []) {
                break;
            }

            $added = 0;
            foreach ($batch as $post) {
                if (isset($seen[$post['id']]) === true) {
                    continue;
                }

                $seen[$post['id']] = true;
                $added++;
                if ($filter === '' || matches_keyword_rules($post['title'], $filter) === true) {
                    $posts[] = $post;
                }
            }

            if ($added === 0 || count($posts) >= $limit) {
                break;
            }

            $nextPage = $this->getNextBoostyPage($dom, $page);
            if ($nextPage === null) {
                break;
            }

            $fragment = $this->fetchBoostyPageFragment($baseUri, $nextPage);
            if ($fragment === null) {
                break;
            }

            $dom = $fragment;
            $page = $nextPage;
        }

        return $posts;
    }

    private function getNextBoostyPage(\Dom\HTMLDocument $dom, int $currentPage): ?int
    {
        $button = $dom->querySelector('#btn-next-page');
        $nextAttr = $button !== null ? $button->getAttribute('data-page') : null;
        if ($nextAttr === null || preg_match('/^\d+$/', $nextAttr) !== 1) {
            return null;
        }

        $next = (int) $nextAttr;
        return $next > $currentPage ? $next : null;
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
            return preg_match('#(?:^|/)boosty/([A-Za-z0-9_.-]+)#', $input, $match) === 1 ? $match[1] : '';
        }

        return preg_match('/^[A-Za-z0-9_.-]+$/', $input) === 1 ? $input : '';
    }

    /**
     * @return list<array{id: int, title: string, uri: string, date: int|null, tags: list<string>}>
     */
    private function extractBoostyPosts(\Dom\HTMLDocument $dom): array
    {
        $posts = [];

        foreach ($dom->querySelectorAll('div.card') as $card) {
            $rawId = $card->getAttribute('id') ?? '';
            if (preg_match('/^\d+$/', $rawId) !== 1) {
                continue;
            }

            $titleNode = $card->querySelector('h5.card-title');
            if ($titleNode === null) {
                continue;
            }

            $title = strip_invisible_unicode(trim($titleNode->textContent ?? ''));
            if ($title === '') {
                continue;
            }

            $dateNode = $card->querySelector('p.date[data-date]');
            $date = $dateNode !== null ? $this->parseSiteDate($dateNode->getAttribute('data-date') ?? '') : null;

            $tags = [];
            foreach ($card->querySelectorAll('a[href^="/boosty/tag/"]') as $tagNode) {
                $tag = trim($tagNode->textContent ?? '');
                if ($tag !== '' && in_array($tag, $tags, true) === false) {
                    $tags[] = $tag;
                }
            }

            $posts[] = [
                'id' => (int) $rawId,
                'title' => $title,
                'uri' => self::URI . '/boosty/post/' . $rawId,
                'date' => $date,
                'tags' => $tags,
            ];
        }

        return $posts;
    }

    private function parseSiteDate(string $value): ?int
    {
        if ($value === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, new \DateTimeZone(self::SITE_TIMEZONE));
        return $parsed !== false ? $parsed->getTimestamp() : null;
    }

    private function fetchBoostyPostContent(string $postUri): string
    {
        $cacheKey = 'boosty_post_' . md5($postUri);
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

        $node = parseHtmlDocument($html)->querySelector('#postContent');
        if ($node === null) {
            return '';
        }

        $this->makeUrlsAbsolute($node, $postUri);
        $content = break_annoying_html_tags($node->innerHTML);
        if ($content !== '') {
            $this->saveCacheValue($cacheKey, $content, self::BOOSTY_CACHE_TTL);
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
     * @param array{id: int, title: string, author: string, uri: string, date: int|null} $book
     * @return array<string, mixed>
     */
    private function buildItem(array $book, string $author): array
    {
        $meta = $this->fetchBookMeta($book['id']);
        $coverUri = media_embed_url_to_data_uri(
            self::URI . '/cover/' . $book['id'],
            $this->cache,
            self::COVER_CACHE_TTL,
            media_embed_parse_size('2m'),
            $this->getProfile(),
            $this->logger,
            1,
            ['timeout' => self::PROXY_TIMEOUT_MS, 'cache_ttl' => self::COVER_CACHE_TTL]
        );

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

    private function buildItemTitle(string $bookTitle, string $chapter): string
    {
        $prefix = $chapter !== '' ? $chapter : 'New chapter';
        return $prefix . ' - ' . $bookTitle;
    }

    private function buildItemContent(string $bookTitle, string $description, string $readerLink, string $coverUri): string
    {
        $parts = [];

        if ($coverUri !== '') {
            $parts[] = sprintf('<img src="%s" alt="%s" />', e($coverUri), e($bookTitle));
        }
        if ($description !== '') {
            $parts[] = '<p>' . e($description) . '</p>';
        }
        $parts[] = '<p><a href="' . e($readerLink) . '">Read online</a></p>';

        return implode(' ', $parts);
    }
}
