<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class TheWhiteboardBridge extends BridgeAbstract
{
    public const NAME = 'The Whiteboard';
    public const URI = 'https://www.the-whiteboard.com/';
    public const DESCRIPTION = 'Get the latest comic from The Whiteboard';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';
    private const string IMAGE_STYLE = 'max-width:100%;height:auto';

    public const PARAMETERS = ['' => [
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
            'title' => 'Download the comic server-side and embed it as a data URI. Auto enables this whenever a proxy profile is selected',
        ],
    ]];

    public function collectData(): void
    {
        $dom = $this->fetchDom(self::URI);

        $comicContainer = $dom->querySelectorAll('center')->item(1);
        if ($comicContainer instanceof \Dom\Element === false) {
            throwServerException('Could not find the comic container on the page.');
        }

        $img = $comicContainer->querySelector('img');
        $imgSrc = trim($img?->getAttribute('src') ?? '');
        if ($imgSrc === '') {
            throwServerException('Could not find the comic image.');
        }
        $imgUrl = urljoin(self::URI, $imgSrc);

        $dateStr = preg_match('/\d{4}-\d{2}-\d{2}/', $comicContainer->textContent ?? '', $match) === 1 ? $match[0] : '';
        if ($dateStr === '') {
            throwServerException('Could not find the comic date.');
        }

        $src = $this->shouldEmbedImages() === true ? $this->embedImage($imgUrl) : $imgUrl;
        $content = sprintf('<img src="%s" alt="%s" style="%s">', e($src), e($dateStr), self::IMAGE_STYLE);

        $item = [
            'title' => $dateStr,
            'uri' => $imgUrl,
            'content' => $content,
            'uid' => $imgUrl,
        ];
        $timestamp = strtotime($dateStr);
        if ($timestamp !== false) {
            $item['timestamp'] = $timestamp;
        }

        $this->items[] = $item;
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

    private function fetchDom(string $url): \Dom\HTMLDocument
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getSimpleHTMLDOM($url);
        }

        return getProtectedSimpleHTMLDOM($url, $profile, [
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => self::CACHE_TIMEOUT,
        ]);
    }
}
