<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function strip_invisible_unicode;
use function urljoin;

final class ABolaBridge extends BridgeAbstract
{
    public const NAME = 'A Bola';
    public const URI = 'https://www.abola.pt';
    public const DESCRIPTION = 'Returns news from the Portuguese sports newspaper A BOLA';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 1800;

    private const int DEFAULT_LIMIT = 10;
    private const int MAX_LIMIT = 30;
    private const int ARTICLE_CACHE_TTL = 604800;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const string EMBED_MAX_SIZE = '2m';
    private const string ARTICLE_PATH_PATTERN = '#^/noticias/[^/]+-(\d{14,})$#';
    private const string IMAGE_STYLE = 'max-width:100%; height:auto; display:block; margin:8px 0';

    public const PARAMETERS = [
        'Section' => [
            'feed' => [
                'name' => 'Section',
                'type' => 'list',
                'values' => [
                    'Latest news' => 'noticias',
                    'National football' => 'nacional',
                    'International football' => 'internacional',
                    'National team' => 'selecao',
                    'Transfers' => 'mercado',
                    'Other sports' => 'modalidades',
                    'Handball' => 'andebol',
                    'Formula 1' => 'formula-1',
                    'Football' => 'futebol',
                    'A BOLA TV' => 'a-bola-tv',
                ],
                'defaultValue' => 'noticias',
            ],
        ],
        'Custom section' => [
            'path' => [
                'name' => 'Section path',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'basquetebol',
                'pattern' => '[a-z0-9\-]+',
                'title' => 'Section path from the URL: the part after https://www.abola.pt/',
            ],
        ],
        'global' => [
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
                'title' => 'Maximum number of articles to return (max 30). Each article costs one extra request on a cold cache',
            ],
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'FlareSolverr' => 'flaresolverr',
                    'Trawl' => 'trawl',
                    'Cloudflare WARP' => 'cf',
                ],
                'defaultValue' => self::DEFAULT_PROXY_PROFILE,
                'title' => 'Server-side profile used for every request. Configure PROXY_PROFILE_FLARESOLVERR_URL, PROXY_PROFILE_TRAWL_URL or PROXY_PROFILE_CF_PROXY_URL first',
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
                'title' => 'Download images and embed them as data URIs, so readers need no direct access to the site. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    public function getURI(): string
    {
        return self::URI . '/' . $this->sectionPath();
    }

    public function getName(): string
    {
        if ($this->queriedContext === 'Section') {
            $label = $this->getKey('feed');
            if ($label !== null) {
                return self::NAME . ' | ' . $label;
            }
        }

        $path = trim((string) $this->getInput('path'));

        return $path !== '' ? self::NAME . ' | ' . $path : self::NAME;
    }

    public function collectData(): void
    {
        $limit = max(1, min(self::MAX_LIMIT, (int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT)));
        $links = $this->articleLinks($this->fetchDom($this->getURI()));

        if ($links === []) {
            throwServerException('No article links found. The section may be empty or the page layout has changed.');
        }

        usort($links, static function (array $a, array $b): int {
            $order = strcmp(substr($b['id'], 0, 14), substr($a['id'], 0, 14));

            return $order !== 0 ? $order : strcmp($b['id'], $a['id']);
        });

        foreach (array_slice($links, 0, $limit) as $link) {
            $this->items[] = $this->buildItem($link['id'], $link['uri']);
        }
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['flaresolverr', 'trawl', 'cf'], true) === true ? $profile : self::DEFAULT_PROXY_PROFILE;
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
            self::ARTICLE_CACHE_TTL,
            media_embed_parse_size(self::EMBED_MAX_SIZE),
            $profile !== self::DEFAULT_PROXY_PROFILE ? $profile : null,
            $this->logger,
            1,
            ['timeout' => self::PROXY_TIMEOUT_MS]
        );
    }

    /**
     * @return list<array{id: string, uri: string}>
     */
    private function articleLinks(\Dom\HTMLDocument $dom): array
    {
        $links = [];
        $seen = [];

        foreach ($dom->querySelectorAll('a[href]') as $anchor) {
            $href = trim($anchor->getAttribute('href') ?? '');
            if ($href === '') {
                continue;
            }

            $path = parse_url($href, PHP_URL_PATH);
            if (is_string($path) === false) {
                continue;
            }

            if (preg_match(self::ARTICLE_PATH_PATTERN, $path, $matches) !== 1) {
                continue;
            }

            $id = $matches[1];
            if (isset($seen[$id]) === true) {
                continue;
            }

            $seen[$id] = true;
            $links[] = ['id' => $id, 'uri' => urljoin(self::URI . '/', $path)];
        }

        return $links;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildItem(string $id, string $uri): array
    {
        $meta = $this->articleMeta($uri);
        $title = $meta['title'];
        if ($title === '') {
            $title = $this->slugTitle($uri);
        }

        $content = '';
        if ($meta['image'] !== '') {
            $image = $this->shouldEmbedImages() === true ? $this->embedImage($meta['image']) : $meta['image'];
            $content .= '<p><a href="' . e($uri) . '"><img src="' . e($image) . '" alt="' . e($title) . '" style="' . self::IMAGE_STYLE . '"></a></p>';
        }
        if ($meta['lead'] !== '') {
            $content .= '<p>' . e($meta['lead']) . '</p>';
        }

        $item = [
            'title' => $title,
            'uri' => $uri,
            'uid' => 'abola-' . $id,
            'content' => $content !== '' ? $content : e($title),
        ];

        if ($meta['author'] !== '') {
            $item['author'] = $meta['author'];
        }

        $timestamp = $this->timestampFromId($id);
        if ($timestamp !== null) {
            $item['timestamp'] = $timestamp;
        }

        return $item;
    }

    /**
     * @return array{title: string, lead: string, image: string, author: string}
     */
    private function articleMeta(string $uri): array
    {
        $empty = ['title' => '', 'lead' => '', 'image' => '', 'author' => ''];
        $cacheKey = 'article_' . md5($uri);
        $cached = $this->loadCacheValue($cacheKey);

        if (is_array($cached) === true) {
            $restored = $empty;
            foreach ($empty as $field => $unused) {
                $value = $cached[$field] ?? null;
                if (is_string($value) === true) {
                    $restored[$field] = $value;
                }
            }

            if ($restored['title'] !== '') {
                return $restored;
            }
        }

        try {
            $dom = $this->fetchDom($uri, self::ARTICLE_CACHE_TTL);
        } catch (\Throwable $e) {
            $this->logger?->info('abola: could not fetch article ' . $uri . ': ' . $e->getMessage());

            return $empty;
        }

        $meta = $empty;
        $heading = $dom->querySelector('h1');
        $meta['title'] = $this->clean($heading !== null ? ($heading->textContent ?? '') : $this->metaContent($dom, 'meta[property="og:title"]'));
        $meta['lead'] = $this->clean($this->metaContent($dom, 'meta[property="og:description"]'));
        $meta['author'] = $this->clean($this->metaContent($dom, 'meta[name="author"]'));

        $image = $this->metaContent($dom, 'meta[property="og:image"]');
        if ($image !== '') {
            $meta['image'] = urljoin(self::URI . '/', $image);
        }

        if ($meta['title'] !== '') {
            $this->saveCacheValue($cacheKey, $meta, self::ARTICLE_CACHE_TTL);
        }

        return $meta;
    }

    private function metaContent(\Dom\HTMLDocument $dom, string $selector): string
    {
        $node = $dom->querySelector($selector);

        return $node !== null ? trim($node->getAttribute('content') ?? '') : '';
    }

    private function clean(string $text): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', strip_invisible_unicode($text));

        return trim(is_string($collapsed) === true ? $collapsed : $text);
    }

    private function slugTitle(string $uri): string
    {
        $path = parse_url($uri, PHP_URL_PATH);
        $slug = is_string($path) === true ? basename($path) : '';
        $slug = preg_replace('/-\d{14,}$/', '', $slug);
        $words = str_replace('-', ' ', is_string($slug) === true ? $slug : '');

        return trim($words) !== '' ? ucfirst(trim($words)) : 'A Bola article';
    }

    private function timestampFromId(string $id): ?int
    {
        $date = \DateTimeImmutable::createFromFormat('!YmdHis', substr($id, 0, 14), new \DateTimeZone('UTC'));

        return $date !== false ? $date->getTimestamp() : null;
    }

    private function sectionPath(): string
    {
        if ($this->queriedContext === 'Custom section') {
            $path = trim((string) $this->getInput('path'));
            if ($path !== '') {
                return $path;
            }
        }

        $feed = (string) $this->getInput('feed');

        return $feed !== '' ? $feed : 'noticias';
    }
}
