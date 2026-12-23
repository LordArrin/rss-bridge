<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class TomsToucheBridge extends BridgeAbstract
{
    public const NAME = 'Toms Touche';
    public const URI = 'https://taz.de/#!tom=tomdestages';
    public const DESCRIPTION = 'Your daily dose of Toms Touche';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const string FETCH_URL = 'https://taz.de/';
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
        $dom = $this->fetchDom(self::FETCH_URL);

        $dateNode = $dom->querySelector('p[x-ref]');
        if ($dateNode === null) {
            throwServerException('Could not find the date element.');
        }
        $dateStr = trim($dateNode->textContent ?? '');
        $date = \DateTimeImmutable::createFromFormat('!d.m.Y', $dateStr, new \DateTimeZone('Europe/Berlin'));
        if ($date === false) {
            throwServerException('Invalid date format: ' . $dateStr);
        }

        $image = $dom->querySelector('img[alt="tom des tages"]');
        if ($image === null) {
            throwServerException('Could not find the comic image.');
        }
        $src = trim($image->getAttribute('src') ?? '');
        if ($src === '') {
            throwServerException('Image src is empty.');
        }
        $imgUrl = urljoin(self::FETCH_URL, $src);

        $src = $this->shouldEmbedImages() === true ? $this->embedImage($imgUrl) : $imgUrl;
        $content = sprintf('<img src="%s" alt="%s" style="%s">', e($src), e($dateStr), self::IMAGE_STYLE);

        $this->items[] = [
            'title' => 'Toms Touche - ' . $dateStr,
            'uri' => self::URI,
            'timestamp' => $date->getTimestamp(),
            'content' => $content,
            'uid' => $imgUrl,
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
