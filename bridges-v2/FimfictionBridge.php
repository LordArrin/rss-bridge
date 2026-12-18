<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Http\FeedDeadline;

use function break_annoying_html_tags;
use function e;
use function media_embed_url_to_data_uri;
use function urljoin;

final class FimfictionBridge extends BridgeAbstract
{
    public const NAME = 'Fimfiction Updates';
    public const URI = 'https://www.fimfiction.net/';
    public const DESCRIPTION = 'Returns chapter updates for stories on Fimfiction';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const int FETCH_LIMIT = 3;
    private const int STORY_CACHE_TTL = 900;
    private const int CHAPTER_CACHE_TTL = 604800;
    private const int IMAGE_CACHE_TTL = 604800;
    private const int IMAGE_MAX_SIZE = 8388608;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const int CHAPTER_TIMEOUT_MS = 30000;
    private const int MIN_PROXY_TIMEOUT_MS = 5000;

    private const float FETCH_RESERVE_SECONDS = 3.0;

    private const string CAMO_HOST = 'camo.fimfiction.net';
    private const string DEFAULT_PROXY = 'trawl';
    private const string COOKIE_DOMAIN = 'www.fimfiction.net';

    private const array JUNK_TAGS = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select'];

    private const array CSS = [
        'wrapper' => 'font-size:14px; line-height:1.6; word-wrap:break-word;',
        'scene-break' => 'text-align:center; color:#888; margin:1.5em 0; font-size:1.2em; letter-spacing:0.5em;',
        'chapter-link' => 'margin:0.5em 0;',
    ];

    public const CONFIGURATION = [
        'session_token' => ['required' => false],
        'signing_key' => ['required' => false],
    ];

    public const PARAMETERS = [
        '' => [
            'story_id' => [
                'name' => 'Story ID',
                'type' => 'text',
                'required' => true,
                'pattern' => '\d+',
                'exampleValue' => '550684',
            ],
            'full_content' => [
                'name' => 'Fetch full chapters',
                'type' => 'checkbox',
                'defaultValue' => false,
            ],
        ],
        'global' => [
            'proxy_profile' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'FlareSolverr' => 'flaresolverr',
                    'Trawl' => 'trawl',
                ],
                'title' => 'Server-side profile used for every request. Configure PROXY_PROFILE_FLARESOLVERR_URL or PROXY_PROFILE_TRAWL_URL first',
                'required' => true,
                'defaultValue' => self::DEFAULT_PROXY,
            ],
        ],
    ];

    private string $storyTitle = '';
    private string $storyImage = '';
    private string $proxyProfile = self::DEFAULT_PROXY;

    public function getName(): string
    {
        return $this->storyTitle !== '' ? $this->storyTitle : parent::getName();
    }

    public function getURI(): string
    {
        $storyId = trim((string) $this->getInput('story_id'));

        return $storyId !== '' ? $this->storyUrl($storyId) : parent::getURI();
    }

    public function getIcon(): string
    {
        return $this->storyImage !== '' ? $this->storyImage : parent::getIcon();
    }

    public function collectData(): void
    {
        $storyId = trim((string) $this->getInput('story_id'));
        if (preg_match('/^\d+$/', $storyId) !== 1) {
            throwClientException('Invalid story ID: expected digits only, e.g. 582300.');
        }

        $profile = (string) $this->getInput('proxy_profile');
        $this->proxyProfile = $profile !== '' ? $profile : self::DEFAULT_PROXY;

        $dom = $this->fetchPage($this->storyUrl($storyId), self::STORY_CACHE_TTL);
        $chapterList = $dom->querySelector('ul.chapters');
        if ($chapterList === null) {
            throwClientException($this->detectStoryError($dom) ?? 'Could not find the chapter list. The story may be private, deleted or unavailable.');
        }

        $this->storyTitle = $this->extractStoryTitle($dom);
        $this->storyImage = $this->extractStoryImage($dom);
        $author = $this->extractAuthor($dom);
        $fullContent = (bool) $this->getInput('full_content');

        foreach ($this->extractChapters($chapterList) as $chapter) {
            $item = [
                'title' => $chapter['title'],
                'uri' => $chapter['uri'],
                'author' => $author,
                'content' => $fullContent === true ? $this->buildFullContent($chapter['uri']) : $this->buildLinkContent($chapter['uri']),
                'uid' => $chapter['uri'],
            ];

            if ($chapter['timestamp'] !== null) {
                $item['timestamp'] = $chapter['timestamp'];
            }

            $this->items[] = $item;
        }

        if ($this->items === []) {
            throwServerException('No chapters found for this story.');
        }
    }

    private function storyUrl(string $storyId): string
    {
        return self::URI . 'story/' . $storyId . '/';
    }

    private function fetchPage(string $url, int $cacheTtl, ?int $timeoutMs = null): \Dom\HTMLDocument
    {
        $html = getProtectedContents($url, $this->proxyProfile, $this->proxyOptions($cacheTtl, $timeoutMs ?? $this->proxyTimeoutMs()));
        if ($html === '') {
            throwServerException('Empty response from ' . $url);
        }

        return parseHtmlDocument($html);
    }

    /**
     * @return array{cookies: list<array{name: string, value: string, domain: string}>, cache_ttl: int, timeout: int}
     */
    private function proxyOptions(int $cacheTtl, int $timeoutMs): array
    {
        $cookies = [
            ['name' => 'view_mature', 'value' => 'true', 'domain' => self::COOKIE_DOMAIN],
        ];

        $sessionToken = (string) $this->getOption('session_token');
        $signingKey = (string) $this->getOption('signing_key');
        if ($sessionToken !== '' && $signingKey !== '') {
            $cookies[] = ['name' => 'session_token', 'value' => $sessionToken, 'domain' => self::COOKIE_DOMAIN];
            $cookies[] = ['name' => 'signing_key', 'value' => $signingKey, 'domain' => self::COOKIE_DOMAIN];
        }

        return ['cookies' => $cookies, 'cache_ttl' => $cacheTtl, 'timeout' => $timeoutMs];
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

    private function chapterTimeoutMs(): int
    {
        $budgetMs = (int) (($this->remainingSeconds() - self::FETCH_RESERVE_SECONDS) * 1000);

        return clamp($budgetMs, self::MIN_PROXY_TIMEOUT_MS, self::CHAPTER_TIMEOUT_MS);
    }

    private function detectStoryError(\Dom\HTMLDocument $dom): ?string
    {
        $body = $dom->querySelector('body');
        $text = $body !== null ? ($body->textContent ?? '') : '';

        return match (true) {
            stripos($text, 'Story not found') !== false => 'This story has been deleted or does not exist.',
            stripos($text, 'This story is not available') !== false => 'This story is not available in your region.',
            stripos($text, 'You must be logged in') !== false => 'This story requires login to view.',
            stripos($text, 'Mature Content') !== false => 'This story contains mature content and requires authentication.',
            default => null,
        };
    }

    private function extractStoryTitle(\Dom\HTMLDocument $dom): string
    {
        $node = $dom->querySelector('a.story_name');
        $title = $node !== null ? trim($node->textContent ?? '') : '';
        if ($title !== '') {
            return $title;
        }

        $pageNode = $dom->querySelector('title');
        $pageTitle = $pageNode !== null ? trim($pageNode->textContent ?? '') : '';

        return trim(str_replace('- Fimfiction', '', $pageTitle));
    }

    private function extractAuthor(\Dom\HTMLDocument $dom): string
    {
        $node = $dom->querySelector('div.info-container a[href*="/user/"]') ?? $dom->querySelector('a[href*="/user/"]');
        $author = $node !== null ? trim($node->textContent ?? '') : '';

        return $author !== '' ? $author : 'Unknown';
    }

    private function extractStoryImage(\Dom\HTMLDocument $dom): string
    {
        $img = $dom->querySelector('[class*="story_container__story_image"] img');
        $src = $img !== null ? trim($img->getAttribute('src') ?? '') : '';
        if ($src === '') {
            return '';
        }

        $absolute = urljoin(self::URI, $src);

        return $this->decodeCamoUrl($absolute) ?? $absolute;
    }

    /**
     * Chapters are ordered by publication date, with the position in the chapter list
     * breaking ties (Fimfiction exposes day-granular dates only).
     *
     * @return list<array{title: string, uri: string, timestamp: int|null}>
     */
    private function extractChapters(\Dom\Element $chapterList): array
    {
        $chapters = [];
        $order = 0;

        foreach ($chapterList->querySelectorAll('li') as $chapter) {
            $link = $chapter->querySelector('.title-box a.chapter-title');
            if ($link === null) {
                continue;
            }

            $href = trim($link->getAttribute('href') ?? '');
            $title = trim($link->textContent ?? '');
            if ($href === '' || $title === '') {
                continue;
            }

            $order++;
            $chapters[] = [
                'title' => $title,
                'uri' => urljoin(self::URI, $href),
                'timestamp' => $this->chapterTimestamp($chapter),
                'order' => $order,
            ];
        }

        usort($chapters, static fn(array $a, array $b): int => [$b['timestamp'] ?? 0, $b['order']] <=> [$a['timestamp'] ?? 0, $a['order']]);

        $latest = [];
        foreach (array_slice($chapters, 0, self::FETCH_LIMIT) as $chapter) {
            $latest[] = ['title' => $chapter['title'], 'uri' => $chapter['uri'], 'timestamp' => $chapter['timestamp']];
        }

        return $latest;
    }

    private function chapterTimestamp(\Dom\Element $chapter): ?int
    {
        $node = $chapter->querySelector('.title-box .date');
        $text = $node !== null ? trim($node->textContent ?? '') : '';
        if ($text === '') {
            return null;
        }

        if (preg_match('/(\d{1,2})(?:st|nd|rd|th)\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\s+(\d{4})/', $text, $matches) === 1) {
            $date = \DateTimeImmutable::createFromFormat('!j M Y', $matches[1] . ' ' . $matches[2] . ' ' . $matches[3], new \DateTimeZone('UTC'));
            if ($date !== false) {
                return $date->getTimestamp();
            }
        }

        $timestamp = strtotime($text);

        return $timestamp !== false && $timestamp > 0 ? $timestamp : null;
    }

    private function buildFullContent(string $uri): string
    {
        $minRequired = self::MIN_PROXY_TIMEOUT_MS / 1000.0 + self::FETCH_RESERVE_SECONDS;
        if ($this->remainingSeconds() < $minRequired) {
            $this->logger?->info('fimfiction: request budget low, link fallback for ' . $uri);

            return $this->buildLinkContent($uri);
        }

        try {
            $dom = $this->fetchPage($uri, self::CHAPTER_CACHE_TTL, $this->chapterTimeoutMs());
        } catch (\Throwable $e) {
            $this->logger?->warning('fimfiction: failed to load chapter ' . $uri . ': ' . $e->getMessage());

            return $this->buildLinkContent($uri);
        }

        $body = $dom->querySelector('#chapter-body .bbcode');
        if ($body === null) {
            $this->logger?->warning('fimfiction: chapter body not found at ' . $uri);

            return $this->buildLinkContent($uri);
        }

        $this->prepareChapterBody($body, $uri);

        return $this->wrap(break_annoying_html_tags($body->innerHTML));
    }

    private function prepareChapterBody(\Dom\Element $body, string $baseUrl): void
    {
        foreach ($body->querySelectorAll(implode(', ', self::JUNK_TAGS)) as $junk) {
            $junk->remove();
        }

        $this->styleSceneBreaks($body);
        $this->embedImages($body, $baseUrl);
    }

    private function styleSceneBreaks(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('hr') as $hr) {
            $document = $hr->ownerDocument;
            if ($document === null) {
                $hr->remove();
                continue;
            }

            $break = $document->createElement('p');
            $break->setAttribute('style', self::CSS['scene-break']);
            $break->textContent = '• • •';
            $hr->replaceWith($break);
        }
    }

    private function embedImages(\Dom\Element $body, string $baseUrl): void
    {
        foreach ($body->querySelectorAll('img[src]') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src === '' || str_starts_with($src, 'data:') === true) {
                continue;
            }

            $resolved = $this->resolveImageUrl(urljoin($baseUrl, $src));
            $embedded = media_embed_url_to_data_uri(
                $resolved['url'],
                $this->cache,
                self::IMAGE_CACHE_TTL,
                self::IMAGE_MAX_SIZE,
                $resolved['proxy'],
                $this->logger,
                1
            );

            $img->setAttribute('src', $embedded !== '' ? $embedded : $resolved['url']);
        }
    }

    /**
     * @return array{url: string, proxy: string|null}
     */
    private function resolveImageUrl(string $url): array
    {
        $decoded = $this->decodeCamoUrl($url);
        if ($decoded !== null) {
            return ['url' => $decoded, 'proxy' => null];
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host) === true && strtolower($host) === self::CAMO_HOST) {
            return ['url' => $url, 'proxy' => $this->proxyProfile];
        }

        return ['url' => $url, 'proxy' => null];
    }

    private function decodeCamoUrl(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (is_string($host) === false || strtolower($host) !== self::CAMO_HOST) {
            return null;
        }

        $query = parse_url($url, PHP_URL_QUERY);
        if (is_string($query) === false || $query === '') {
            return null;
        }

        $params = [];
        parse_str($query, $params);
        $original = $params['url'] ?? null;
        if (is_string($original) === false || $original === '') {
            return null;
        }

        $scheme = parse_url($original, PHP_URL_SCHEME);
        $originalHost = parse_url($original, PHP_URL_HOST);
        if (is_string($originalHost) === false || $originalHost === '' || in_array($scheme, ['http', 'https'], true) === false) {
            return null;
        }

        return $original;
    }

    private function buildLinkContent(string $uri): string
    {
        return $this->wrap('<p style="' . self::CSS['chapter-link'] . '">New chapter published - ' . $this->anchor($uri, 'read full') . '</p>');
    }

    private function anchor(string $uri, string $label): string
    {
        return '<a href="' . e($uri) . '">' . e($label) . '</a>';
    }

    private function wrap(string $html): string
    {
        return '<div style="' . self::CSS['wrapper'] . '">' . $html . '</div>';
    }
}
