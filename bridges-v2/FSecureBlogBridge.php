<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function read_json_path;
use function urljoin;

final class FSecureBlogBridge extends BridgeAbstract
{
    public const NAME = 'F-Secure Blog';
    public const URI = 'https://www.f-secure.com';
    public const DESCRIPTION = 'Returns articles from the F-Secure blog';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const int MAX_ITEMS = 20;
    private const int ARTICLE_CACHE_TTL = 86400;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    private const array CSS = [
        'wrapper' => 'font-size:14px; line-height:1.6; word-wrap:break-word;',
        'img' => 'display:block; max-width:100%; height:auto; margin:12px 0;',
        'meta' => 'margin:8px 0; font-size:13px; color:#555;',
    ];

    public const PARAMETERS = [
        '' => [
            'topics' => [
                'name' => 'Blog topics',
                'exampleValue' => 'hacking',
                'title' => 'Comma-separated topic slugs; empty or all disables filtering',
            ],
            'language' => [
                'name' => 'Language',
                'required' => true,
                'defaultValue' => 'en',
                'pattern' => '[a-z]{2}',
                'exampleValue' => 'en',
            ],
            'oldest_date' => [
                'name' => 'Oldest article date',
                'exampleValue' => '-6 months',
            ],
        ],
        'global' => [
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                ],
                'defaultValue' => self::DEFAULT_PROXY_PROFILE,
                'title' => 'Configure PROXY_PROFILE_CF_PROXY_URL first',
            ],
            'embed_images' => [
                'name' => 'Embed images',
                'type' => 'list',
                'values' => [
                    'Auto (follow proxy)' => 'auto',
                    'Always embed' => 'on',
                    'Never embed' => 'off',
                ],
                'defaultValue' => 'auto',
            ],
        ],
    ];

    public function getURI(): string
    {
        $language = strtolower(trim((string) ($this->getInput('language') ?? 'en')));

        return self::URI . '/' . ($language !== '' ? $language : 'en');
    }

    public function collectData(): void
    {
        $language = strtolower(trim((string) ($this->getInput('language') ?? 'en')));
        $language = $language !== '' ? $language : 'en';

        $oldestInput = trim((string) $this->getInput('oldest_date'));
        $parsedOldest = $oldestInput !== '' ? strtotime($oldestInput) : false;
        $oldest = $parsedOldest !== false ? $parsedOldest : 0;

        $topics = [];
        foreach (explode(',', (string) $this->getInput('topics')) as $topic) {
            $topic = trim($topic);
            if ($topic !== '' && strtolower($topic) !== 'all') {
                $topics[] = $topic;
            }
        }

        $apiUrl = self::URI . '/apiv2/articles/' . rawurlencode($language);

        try {
            $data = Json::decode($this->fetchContents($apiUrl, ['Accept: application/json']));
        } catch (\JsonException $e) {
            throwServerException('Invalid JSON from the F-Secure articles API: ' . $e->getMessage());
        }

        if (is_array($data) === false) {
            throwServerException('Unexpected response from the F-Secure articles API');
        }

        foreach ($data as $entry) {
            if (count($this->items) >= self::MAX_ITEMS) {
                break;
            }

            if (is_array($entry) === false || ($entry['typeOfNews'] ?? '') !== 'article') {
                continue;
            }

            $path = $entry['url'] ?? null;
            if (is_string($path) === false || $path === '') {
                continue;
            }

            $published = $entry['firstPublishedAt'] ?? null;
            $parsedDate = is_string($published) === true ? strtotime($published) : false;
            $timestamp = $parsedDate !== false ? $parsedDate : 0;
            if ($timestamp < $oldest) {
                continue;
            }

            $rawTopics = $entry['topic'] ?? null;
            $entryTopics = is_array($rawTopics) === true ? array_values(array_filter($rawTopics, is_string(...))) : [];
            if ($topics !== [] && array_intersect($topics, $entryTopics) === []) {
                continue;
            }

            $uri = urljoin(self::URI, $path);
            $body = $this->articleBody($uri);

            $heading = $entry['heading'] ?? null;
            $title = is_string($heading) === true ? trim($heading) : '';

            $image = read_json_path($entry, 'listingImage', 'src');
            $imageUri = is_string($image) === true && $image !== '' ? urljoin(self::URI, $image) : '';

            $content = $body['content'];
            if ($content === '') {
                $description = $entry['description'] ?? null;
                $content = is_string($description) === true && trim($description) !== '' ? '<p>' . e(trim($description)) . '</p>' : '';
            }

            if ($imageUri !== '' && $this->shouldEmbedImages() === true) {
                $content = '<img src="' . e($this->embedImage($imageUri)) . '" style="' . self::CSS['img'] . '" alt="">' . $content;
            }

            $content .= '<p style="' . self::CSS['meta'] . '"><a href="' . e($uri) . '">Read on F-Secure</a></p>';

            $item = [
                'uri' => $uri,
                'uid' => $uri,
                'title' => $title !== '' ? $title : 'Untitled',
                'timestamp' => $timestamp,
                'content' => '<div style="' . self::CSS['wrapper'] . '">' . $content . '</div>',
            ];

            if ($body['author'] !== '') {
                $item['author'] = $body['author'];
            }
            if ($entryTopics !== []) {
                $item['categories'] = $entryTopics;
            }
            if ($imageUri !== '') {
                $item['enclosures'] = [$imageUri];
            }

            $this->items[] = $item;
        }

        if ($this->items === []) {
            throwServerException('No articles matched the selected topics, language and date range.');
        }
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return $profile === 'cf' ? $profile : self::DEFAULT_PROXY_PROFILE;
    }

    private function shouldEmbedImages(): bool
    {
        $mode = (string) $this->getInput('embed_images');

        return match ($mode) {
            'on' => true,
            'off' => false,
            default => $this->getProfile() !== self::DEFAULT_PROXY_PROFILE,
        };
    }

    private function embedImage(string $url): string
    {
        $profile = $this->getProfile();

        return media_embed_url_to_data_uri(
            $url,
            $this->cache,
            self::EMBED_CACHE_TTL,
            media_embed_parse_size(self::EMBED_MAX_SIZE),
            $profile !== self::DEFAULT_PROXY_PROFILE ? $profile : null,
            $this->logger,
            1,
            ['timeout' => self::PROXY_TIMEOUT_MS]
        );
    }

    /**
     * @param list<string> $headers
     */
    private function fetchContents(string $url, array $headers = [], int $cacheTtl = self::CACHE_TIMEOUT): string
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

    private function fetchDom(string $url, int $cacheTtl = self::CACHE_TIMEOUT): \Dom\HTMLDocument
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getSimpleHTMLDOM($url);
        }

        return getProtectedSimpleHTMLDOM($url, $profile, [
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => $cacheTtl,
        ]);
    }

    /**
     * @return array{content: string, author: string}
     */
    private function articleBody(string $uri): array
    {
        $cacheKey = 'article_' . md5($uri . ($this->shouldEmbedImages() === true ? '|embed' : '|plain'));
        $cached = $this->loadCacheValue($cacheKey);
        if (is_array($cached) === true) {
            $content = $cached['content'] ?? null;
            $author = $cached['author'] ?? null;
            if (is_string($content) === true && is_string($author) === true) {
                return ['content' => $content, 'author' => $author];
            }
        }

        try {
            $dom = $this->fetchDom($uri, self::ARTICLE_CACHE_TTL);
        } catch (\Throwable $e) {
            $this->logger?->info('fsecure: could not fetch article ' . $uri . ': ' . $e->getMessage());
            return ['content' => '', 'author' => ''];
        }

        $author = '';
        foreach ($dom->querySelectorAll('script[type="application/ld+json"]') as $script) {
            try {
                $schema = Json::decode($script->textContent ?? '');
            } catch (\JsonException) {
                continue;
            }

            $name = is_array($schema) === true ? read_json_path($schema, 'author', 'name') : null;
            if (is_string($name) === true && trim($name) !== '') {
                $author = trim($name);
                break;
            }
        }

        $container = $dom->querySelector('div[id^="article-content-"]') ?? $dom->querySelector('article, main');
        if ($container === null) {
            return ['content' => '', 'author' => $author];
        }

        foreach ($container->querySelectorAll('script, style, noscript, form, nav') as $junk) {
            $junk->remove();
        }

        foreach ($container->querySelectorAll('a[href]') as $anchor) {
            $href = trim($anchor->getAttribute('href') ?? '');
            if ($href !== '') {
                $anchor->setAttribute('href', urljoin($uri, $href));
            }
        }

        $embed = $this->shouldEmbedImages();
        foreach ($container->querySelectorAll('img') as $img) {
            $src = $this->imageSource($img);
            if ($src !== '') {
                $absolute = urljoin($uri, $src);
                $img->setAttribute('src', $embed === true ? $this->embedImage($absolute) : $absolute);
            }

            $img->setAttribute('style', self::CSS['img']);
            foreach (['width', 'height', 'srcset', 'sizes', 'data-src', 'data-srcset'] as $attribute) {
                $img->removeAttribute($attribute);
            }
        }

        $content = break_annoying_html_tags($container->innerHTML, true);
        if ($content !== '') {
            $this->saveCacheValue($cacheKey, ['content' => $content, 'author' => $author], self::ARTICLE_CACHE_TTL);
        }

        return ['content' => $content, 'author' => $author];
    }

    private function imageSource(\Dom\Element $img): string
    {
        foreach (['src', 'data-src', 'data-srcset', 'srcset'] as $attribute) {
            $value = trim($img->getAttribute($attribute) ?? '');
            if ($value === '' || str_starts_with($value, 'data:') === true) {
                continue;
            }

            if (str_ends_with($attribute, 'srcset') === false) {
                return $value;
            }

            $candidates = explode(',', $value);
            $parts = preg_split('/\s+/', trim(array_last($candidates)));
            if ($parts !== false && $parts !== [] && $parts[0] !== '' && str_starts_with($parts[0], 'data:') === false) {
                return $parts[0];
            }
        }

        return '';
    }
}
