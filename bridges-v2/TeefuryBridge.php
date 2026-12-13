<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class TeefuryBridge extends BridgeAbstract
{
    public const NAME = 'Teefury';
    public const URI = 'https://www.teefury.com';
    public const DESCRIPTION = 'Returns the daily designs';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 10800;

    private const string IMG_STYLE = 'display: block; max-width: 100%; height: auto;';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';
    private const int MEDIA_TIMEOUT_MS = 30000;

    public const PARAMETERS = [
        '' => [
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'defaultValue' => '',
                'values' => [
                    'Direct (no proxy)' => '',
                    'Cloudflare WARP' => 'cf',
                ],
                'title' => 'Route the page request through a server-side profile. Configure PROXY_PROFILE_CF_PROXY_URL first; "Direct" uses the built-in HTTP client',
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
                'title' => 'Download design images server-side and embed them as data URIs, so readers need no direct access to teefury.com. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    public function collectData(): void
    {
        $dom = $this->fetchHtml(self::URI);
        $timestamp = new \DateTimeImmutable('today')->getTimestamp();
        $embedImages = $this->shouldEmbedImages();

        foreach ($dom->querySelectorAll('div.odad-card__wrapper') as $card) {
            $titleNode = $card->querySelector('p.odad-title');
            $productDiv = $card->querySelector('div[id*="img-color-art"]');
            $imgNode = $card->querySelector('div[id*="img-color-art"] img');

            if ($titleNode === null || $productDiv === null || $imgNode === null) {
                continue;
            }

            $title = $this->extractTitle($titleNode);
            $author = trim($titleNode->querySelector('a.odad-title__anchor')->textContent ?? '');
            if ($author === '') {
                $author = 'Unknown';
            }

            $dataLink = $productDiv->getAttribute('data-link') ?? '';
            $uri = $dataLink !== '' ? urljoin(self::URI, $dataLink) : self::URI;

            $imgSrc = $imgNode->getAttribute('src') ?? '';
            $imgUrl = $imgSrc !== '' ? urljoin(self::URI, $imgSrc) : '';
            if ($imgUrl !== '' && $embedImages === true) {
                $imgUrl = $this->embedImage($imgUrl);
            }

            $content = '<a href="' . e($uri) . '">';
            $content .= '<img src="' . e($imgUrl) . '" alt="' . e($title) . '" style="' . self::IMG_STYLE . '" />';
            $content .= '</a>';

            $this->items[] = [
                'title' => $title,
                'author' => $author,
                'uri' => $uri,
                'timestamp' => $timestamp,
                'uid' => $title . '|' . $author,
                'content' => $content,
            ];
        }

        if ($this->items === []) {
            throwServerException('No products found');
        }
    }

    private function extractTitle(\Dom\Element $titleNode): string
    {
        $title = '';
        foreach ($titleNode->childNodes as $child) {
            if ($child instanceof \Dom\Element === true && $child->localName === 'br') {
                break;
            }

            $title .= $child->textContent ?? '';
        }

        $title = trim($title);

        return $title !== '' ? $title : 'Untitled';
    }

    private function shouldEmbedImages(): bool
    {
        $mode = (string) $this->getInput('embed_images');

        return match ($mode) {
            'on' => true,
            'off' => false,
            default => $this->getProfile() !== '',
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
            $profile !== '' ? $profile : null,
            $this->logger,
            1,
            ['timeout' => self::MEDIA_TIMEOUT_MS]
        );
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['cf'], true) === true ? $profile : '';
    }

    private function fetchHtml(string $url): \Dom\HTMLDocument
    {
        $profile = $this->getProfile();
        if ($profile !== '') {
            return getProtectedSimpleHTMLDOM($url, $profile, ['cache_ttl' => self::CACHE_TIMEOUT]);
        }

        $html = getContents($url);
        if ($html === '') {
            throwServerException('Failed to fetch ' . $url);
        }

        return parseHtmlDocument($html);
    }
}
