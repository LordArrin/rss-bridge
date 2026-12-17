<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class SpottschauBridge extends BridgeAbstract
{
    public const NAME = 'Harringers Spottschau';
    public const URI = 'https://spottschau.com/';
    public const DESCRIPTION = 'Returns the latest strip from the "Harringers Spottschau" comic';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 86400;

    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    public const PARAMETERS = [
        '' => [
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
                'title' => 'Download the strip server-side and embed it as a data URI, so readers need no direct access to spottschau.com. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    public function collectData(): void
    {
        $htmlString = $this->fetchContents(self::URI);

        if ($htmlString === '') {
            throwServerException('Failed to fetch content from spottschau.com');
        }

        $dom = parseHtmlDocument($htmlString);

        $src = $dom->querySelector('div.strip > a')?->querySelector('img')?->getAttribute('src');

        if ($src === null || $src === '') {
            throwServerException('Could not find strip image on the page.');
        }

        $absoluteSrc = urljoin(self::URI, $src);
        $displaySrc = $this->shouldEmbedImages() === true ? $this->embedImage($absoluteSrc) : $absoluteSrc;
        $safeSrc = htmlspecialchars($displaySrc, ENT_QUOTES, 'UTF-8');

        $this->items[] = [
            'uri' => self::URI,
            'title' => 'Strip der Woche',
            'content' => '<img src="' . $safeSrc . '">',
            'author' => 'Christoph Harringer',
            'uid' => md5($absoluteSrc),
        ];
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
}
