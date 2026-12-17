<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\FeedParser;

use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class ArsTechnicaBridge extends BridgeAbstract
{
    public const NAME = 'Ars Technica';
    public const URI = 'https://arstechnica.com/';
    public const DESCRIPTION = 'Ars Technica news feeds';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 1800;

    public const PARAMETERS = [
        '' => [
            'channel' => [
                'name' => 'Channel',
                'type' => 'list',
                'values' => [
                    'All' => 'all',
                    'Technology' => 'technology',
                    'Science' => 'science',
                    'Gaming' => 'gaming',
                    'Business' => 'business',
                    'Cars' => 'cars',
                    'Staff' => 'staff',
                ],
                'defaultValue' => 'all',
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'required' => false,
                'defaultValue' => 10,
                'title' => 'Maximum number of articles to fetch',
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
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to arstechnica.com media. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    private const array FEED_URLS = [
        'all' => 'https://feeds.arstechnica.com/arstechnica/index',
        'technology' => 'https://feeds.arstechnica.com/arstechnica/technology-lab',
        'science' => 'https://feeds.arstechnica.com/arstechnica/science',
        'gaming' => 'https://feeds.arstechnica.com/arstechnica/gaming',
        'business' => 'https://feeds.arstechnica.com/arstechnica/business',
        'cars' => 'https://feeds.arstechnica.com/arstechnica/cars',
        'staff' => 'https://feeds.arstechnica.com/arstechnica/staff',
    ];

    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    public function collectData(): void
    {
        $channel = (string)$this->getInput('channel');
        if ($channel === '') {
            $channel = 'all';
        }

        $limitInput = $this->getInput('limit');
        $limit = $limitInput !== null && $limitInput !== '' ? (int)$limitInput : 10;
        if ($limit < 1) {
            $limit = 1;
        }
        if ($limit > 50) {
            $limit = 50;
        }

        $feedUrl = self::FEED_URLS[$channel] ?? self::FEED_URLS['all'];

        $feedContent = $this->fetchContents($feedUrl);
        if ($feedContent === '') {
            throwServerException('Failed to fetch RSS feed from Ars Technica');
        }

        $parser = new FeedParser();
        $feed = $parser->parseFeed($feedContent);

        $count = 0;
        foreach ($feed['items'] ?? [] as $item) {
            if ($count >= $limit) {
                break;
            }

            $articleUrl = $item['uri'] ?? '';
            if ($articleUrl === '') {
                continue;
            }

            $title = $item['title'] ?? 'Untitled';
            $timestamp = $item['timestamp'] ?? time();
            $author = $item['author'] ?? null;
            $content = $this->embedContentImages((string) ($item['content'] ?? ''));

            $this->items[] = [
                'title' => $title,
                'uri' => $articleUrl,
                'content' => $content,
                'timestamp' => $timestamp,
                'author' => $author,
                'uid' => $articleUrl,
            ];

            $count++;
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

    private function embedContentImages(string $html): string
    {
        if ($html === '' || $this->shouldEmbedImages() === false) {
            return $html;
        }

        try {
            $dom = parseHtmlDocument($html);
        } catch (\Throwable $e) {
            $this->logger?->warning('arstechnica: could not parse content for image embedding: ' . $e->getMessage());
            return $html;
        }

        foreach ($dom->querySelectorAll('img[src]') as $img) {
            $src = $img->getAttribute('src') ?? '';
            if ($src === '' || str_starts_with($src, 'data:') === true) {
                continue;
            }
            $img->setAttribute('src', $this->embedImage(urljoin(self::URI, $src)));
        }

        $body = $dom->querySelector('body');
        return $body->innerHTML ?? $html;
    }

    public function getName(): string
    {
        $channel = (string)$this->getInput('channel');
        if ($channel === '' || $channel === 'all') {
            return parent::getName();
        }

        $channelNames = [
            'technology' => 'Technology',
            'science' => 'Science',
            'gaming' => 'Gaming',
            'business' => 'Business',
            'cars' => 'Cars',
            'staff' => 'Staff',
        ];

        $name = $channelNames[$channel] ?? $channel;
        return parent::getName() . ' - ' . $name;
    }

    public function getURI(): string
    {
        $channel = (string)$this->getInput('channel');
        if ($channel === '' || $channel === 'all') {
            return parent::getURI();
        }

        $channelUris = [
            'technology' => 'https://arstechnica.com/technology/',
            'science' => 'https://arstechnica.com/science/',
            'gaming' => 'https://arstechnica.com/gaming/',
            'business' => 'https://arstechnica.com/business/',
            'cars' => 'https://arstechnica.com/cars/',
            'staff' => 'https://arstechnica.com/staff/',
        ];

        return $channelUris[$channel] ?? parent::getURI();
    }
}
