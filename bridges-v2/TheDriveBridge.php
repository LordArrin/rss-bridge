<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

use function e;
use function urljoin;
use function video_embed_iframe;

final class TheDriveBridge extends FeedExpander
{
    public const NAME = 'The Drive';
    public const URI = 'https://www.thedrive.com/';
    public const DESCRIPTION = 'Car news from thedrive.com';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const string IMAGE_STYLE = 'max-width:100%;height:auto';

    public const PARAMETERS = ['' => [
        'proxy' => [
            'name' => 'Proxy profile',
            'type' => 'list',
            'values' => [
                'Direct (no proxy)' => 'direct',
                'Cloudflare WARP' => 'cf',
            ],
            'defaultValue' => 'direct',
            'title' => 'Server-side profile used for the feed and images. Configure PROXY_PROFILE_CF_PROXY_URL first',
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
            'title' => 'Download article images server-side and embed them as data URIs. Auto enables this whenever a proxy profile is selected',
        ],
    ]];

    public function collectData(): void
    {
        $this->collectExpandableDatas(self::URI . 'feed', 20);
    }

    protected function parseItem(array $item): array|false
    {
        $item = parent::parseItem($item);
        if (is_array($item) === false) {
            return false;
        }

        $uri = (string) ($item['uri'] ?? '');
        if (str_contains($uri, 'the-war-zone') === true) {
            return false;
        }

        $content = (string) ($item['content'] ?? '');
        $enclosures = $item['enclosures'] ?? [];
        if (is_array($enclosures) === true) {
            foreach ($enclosures as $attachment) {
                if (is_string($attachment) === true && $attachment !== '') {
                    $content = '<img src="' . e($this->maybeEmbedImage($attachment)) . '" style="' . self::IMAGE_STYLE . '">' . $content;
                }
            }
        }

        if ($content !== '') {
            $content = $this->processContent($content, $uri);
        }

        $item['content'] = $content;
        $item['enclosures'] = [];

        return $item;
    }

    private function processContent(string $html, string $baseUrl): string
    {
        $fragment = parseHtmlFragment($html);
        if ($fragment === null) {
            return $html;
        }

        $body = $fragment->querySelector('body');
        if ($body === null) {
            return $html;
        }

        foreach ($body->querySelectorAll('.wp-block-embed-instagram') as $block) {
            $block->remove();
        }

        $this->replaceYoutubeEmbeds($body);
        $this->fixGettyImages($body);
        $this->embedImages($body, $baseUrl);

        return $body->innerHTML;
    }

    private function replaceYoutubeEmbeds(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('div.lazied-youtube-frame') as $youtubeDiv) {
            $videoId = trim($youtubeDiv->getAttribute('data-video-id') ?? '');
            if ($videoId === '') {
                continue;
            }

            $iframeHtml = video_embed_iframe('https://www.youtube.com/watch?v=' . $videoId, ['width' => 560, 'height' => 315]);
            if ($iframeHtml === '') {
                continue;
            }

            $iframe = parseHtmlFragment($iframeHtml)?->querySelector('iframe');
            if ($iframe !== null) {
                $youtubeDiv->replaceWith($iframe);
            }
        }
    }

    private function fixGettyImages(\Dom\Element $body): void
    {
        foreach ($body->querySelectorAll('img') as $img) {
            $src = $img->getAttribute('src');
            if ($src === null || $src === '') {
                $dataSrc = $img->getAttribute('data-src');
                $dataLazySrc = $img->getAttribute('data-lazy-src');
                if ($dataSrc !== null && $dataSrc !== '') {
                    $img->setAttribute('src', $dataSrc);
                } elseif ($dataLazySrc !== null && $dataLazySrc !== '') {
                    $img->setAttribute('src', $dataLazySrc);
                }
            }
            $img->removeAttribute('data-src');
            $img->removeAttribute('data-lazy-src');
        }
    }

    private function embedImages(\Dom\Element $body, string $baseUrl): void
    {
        foreach ($body->querySelectorAll('img[src]') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src === '' || str_starts_with($src, 'data:') === true) {
                continue;
            }

            $img->setAttribute('src', $this->maybeEmbedImage(urljoin($baseUrl, $src)));
            $img->removeAttribute('srcset');
            $img->removeAttribute('sizes');
        }
    }
}
