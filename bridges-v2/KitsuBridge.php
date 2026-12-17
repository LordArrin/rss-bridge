<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;

final class KitsuBridge extends BridgeAbstract
{
    public const NAME = 'Kitsu Episode Updates';
    public const URI = 'https://kitsu.app';
    public const DESCRIPTION = 'Lists latest upcoming episodes';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        'Episodes from all shows' => [],
        'By show id' => [
            'id' => [
                'name' => 'Show id',
                'type' => 'number',
                'title' => 'Specify the id of the anime show as provided by the api',
                'exampleValue' => '43806',
                'required' => true,
            ],
        ],
        'By show name' => [
            'name' => [
                'name' => 'Show name',
                'title' => 'Copy & paste the exact name from show URL',
                'exampleValue' => 'Chainsaw Man',
                'required' => true,
            ],
        ],
        'By show url path' => [
            'url_path' => [
                'name' => 'Show URL path',
                'title' => 'Copy & paste the exact name from show URL',
                'exampleValue' => 'chainsaw-man',
                'required' => true,
            ],
        ],
        'global' => [
            'number_of_items' => [
                'name' => 'Number of items',
                'type' => 'number',
                'title' => 'Specify the number of items in the resulting feed (max 20)',
                'exampleValue' => 20,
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
            'embed_images' => [
                'name' => 'Embed images',
                'type' => 'list',
                'values' => [
                    'Auto (follow proxy)' => 'auto',
                    'Always embed' => 'on',
                    'Never embed' => 'off',
                ],
                'defaultValue' => 'auto',
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to kitsu.app media. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    private const int MAX_PAGE_SIZE = 20;
    private const int DEFAULT_PAGE_SIZE = 20;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    private const array CSS = [
        'image' => 'display: block; max-width: 500px; height: auto; margin: 10px 0;',
    ];

    public function collectData(): void
    {
        $pageSize = $this->getPageSize();
        $urlApi = $this->buildApiUrl($pageSize);

        $feedContent = json_decode($this->fetchContents($urlApi), true);

        if (is_array($feedContent) === false || isset($feedContent['data']) === false || is_array($feedContent['data']) === false) {
            throwServerException('Invalid API response');
        }

        $animeList = $this->buildAnimeList($feedContent);

        foreach ($feedContent['data'] as $episode) {
            if (is_array($episode) === false) {
                continue;
            }

            $item = $this->buildItem($episode, $animeList);
            if ($item !== null) {
                $this->items[] = $item;
            }
        }

        usort($this->items, fn(array $a, array $b): int => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));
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

    private function getPageSize(): int
    {
        $numberOfItems = $this->getInput('number_of_items');

        if (is_numeric($numberOfItems) === false) {
            return self::DEFAULT_PAGE_SIZE;
        }

        $pageSize = (int)$numberOfItems;

        if ($pageSize < 1 || $pageSize > self::MAX_PAGE_SIZE) {
            return self::DEFAULT_PAGE_SIZE;
        }

        return $pageSize;
    }

    private function buildApiUrl(int $pageSize): string
    {
        $id = $this->getInput('id');
        $name = $this->getInput('name');
        $urlPath = $this->getInput('url_path');

        if ($id !== null && is_string($id) === true && ctype_digit($id) === true) {
            return $this->buildEpisodesApiUrl((int)$id, $pageSize);
        }

        if ($name !== null || $urlPath !== null) {
            $animeId = $this->findAnimeId($name, $urlPath);
            return $this->buildEpisodesApiUrl($animeId, $pageSize);
        }

        return $this->buildAllEpisodesApiUrl($pageSize);
    }

    private function buildEpisodesApiUrl(int $animeId, int $pageSize): string
    {
        $params = [
            'filter[mediaType]' => 'Anime',
            'filter[media_id]' => $animeId,
            'sort' => '-airdate',
            'include' => 'media',
            'page[limit]' => $pageSize,
        ];

        return self::URI . '/api/edge/episodes?' . http_build_query($params);
    }

    private function buildAllEpisodesApiUrl(int $pageSize): string
    {
        $params = [
            'filter[mediaType]' => 'Anime',
            'sort' => '-airdate',
            'include' => 'media',
            'page[limit]' => $pageSize,
        ];

        return self::URI . '/api/edge/episodes?' . http_build_query($params);
    }

    private function findAnimeId(?string $name, ?string $urlPath): int
    {
        if ($urlPath !== null && $urlPath !== '') {
            $params = ['filter[slug]' => $urlPath];
        } else {
            $params = ['filter[text]' => $name];
        }

        $urlApiAnime = self::URI . '/api/edge/anime?' . http_build_query($params);
        $animeList = json_decode($this->fetchContents($urlApiAnime), true);

        if (is_array($animeList) === false || isset($animeList['meta']['count']) === false) {
            throwClientException('Invalid API response');
        }

        if ($animeList['meta']['count'] === 0 || isset($animeList['data'][0]['id']) === false) {
            throwClientException('Show not found');
        }

        return (int)$animeList['data'][0]['id'];
    }

    /**
     * @param array<string, mixed> $feedContent
     * @return array<int, array<string, mixed>>
     */
    private function buildAnimeList(array $feedContent): array
    {
        $animeList = [];

        if (isset($feedContent['included']) === false || is_array($feedContent['included']) === false) {
            return $animeList;
        }

        foreach ($feedContent['included'] as $included) {
            if (is_array($included) === false) {
                continue;
            }

            if (($included['type'] ?? '') === 'anime') {
                $id = (int)($included['id'] ?? 0);
                $animeList[$id] = $included['attributes'] ?? [];
            }
        }

        return $animeList;
    }

    /**
     * @param array<string, mixed> $episode
     * @param array<int, array<string, mixed>> $animeList
     * @return array<string, mixed>|null
     */
    private function buildItem(array $episode, array $animeList): ?array
    {
        $animeId = (int)($episode['relationships']['media']['data']['id'] ?? 0);

        if ($animeId === 0 || isset($animeList[$animeId]) === false) {
            return null;
        }

        $anime = $animeList[$animeId];
        $canonicalTitle = (string)($anime['canonicalTitle'] ?? '');
        $slug = (string)($anime['slug'] ?? '');

        if ($canonicalTitle === '' || $slug === '') {
            return null;
        }

        $episodeNumber = (int)($episode['attributes']['number'] ?? 0);
        $episodeTitle = (string)($episode['attributes']['canonicalTitle'] ?? '');
        $description = (string)($episode['attributes']['description'] ?? '');
        $airdate = (string)($episode['attributes']['airdate'] ?? '');
        $createdAt = (string)($episode['attributes']['createdAt'] ?? '');
        $thumbnail = $episode['attributes']['thumbnail'] ?? null;

        $item = [];
        $item['title'] = e($canonicalTitle) . ': Episode ' . $episodeNumber;
        $item['uri'] = self::URI . '/anime/' . rawurlencode($slug) . '/episodes/' . $episodeNumber;
        $item['uid'] = (string)($episode['id'] ?? '');

        $content = '';

        if (is_array($thumbnail) === true && isset($thumbnail['original']) === true) {
            $thumbnailUrl = (string)$thumbnail['original'];
            if ($thumbnailUrl !== '') {
                if ($this->shouldEmbedImages() === true) {
                    $thumbnailUrl = $this->embedImage($thumbnailUrl);
                }
                $content .= '<img src="' . e($thumbnailUrl) . '" style="' . self::CSS['image'] . '" />';
            }
        }

        if ($episodeTitle !== '') {
            $content .= '<p><strong>' . e($episodeTitle) . '</strong></p>';
        }

        if ($description !== '') {
            $content .= '<p>' . e($description) . '</p>';
        }

        if ($airdate !== '') {
            $content .= '<p><em>Airdate: ' . e($airdate) . '</em></p>';
        }

        $item['content'] = $content;

        if ($createdAt !== '') {
            $timestamp = strtotime($createdAt);
            if ($timestamp !== false) {
                $item['timestamp'] = $timestamp;
            }
        }

        return $item;
    }
}
