<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function urljoin;

final class TheFarSideBridge extends BridgeAbstract
{
    public const NAME = 'The Far Side';
    public const URI = 'https://www.thefarside.com';
    public const DESCRIPTION = 'Returns the daily dose';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const string IMG_STYLE = 'display: block; max-width: 100%; height: auto;';

    public function collectData(): void
    {
        $dom = $this->fetchHtml(self::URI);

        $container = $dom->querySelector('div.tfs-page-container__cows');
        if ($container === null) {
            throwServerException('Container not found');
        }

        $ogUrl = $dom->querySelector('meta[property="og:url"]')?->getAttribute('content') ?? '';
        $uri = $ogUrl !== '' ? $ogUrl : self::URI;

        $titleNode = $container->querySelector('h3');
        if ($titleNode === null) {
            throwServerException('Title not found');
        }

        $title = trim($titleNode->textContent ?? '');
        if ($title === '') {
            throwServerException('Title not found');
        }

        $timestamp = strtotime($title);
        if ($timestamp === false) {
            $timestamp = time();
        }

        $content = '';
        foreach ($container->querySelectorAll('div.card-body') as $card) {
            $image = $card->querySelector('img');
            if ($image === null) {
                continue;
            }

            $imageUrl = $image->getAttribute('data-src') ?? '';
            if ($imageUrl === '') {
                $imageUrl = $image->getAttribute('src') ?? '';
            }
            if ($imageUrl === '') {
                continue;
            }

            $alt = $image->getAttribute('alt') ?? '';
            $caption = $card->querySelector('figcaption')->innerHTML ?? '';

            $content .= '<figure>';
            $content .= '<img title="' . e($caption) . '" src="' . e(urljoin($uri, $imageUrl)) . '" alt="' . e($alt) . '" style="' . self::IMG_STYLE . '" />';
            $content .= '<figcaption>' . $caption . '</figcaption>';
            $content .= '</figure>';
            $content .= '<br />';
        }

        if ($content === '') {
            throwServerException('No comics found');
        }

        $this->items[] = [
            'uri' => $uri,
            'title' => $title,
            'timestamp' => $timestamp,
            'content' => break_annoying_html_tags($content),
            'uid' => $uri !== self::URI ? $uri : $title,
        ];
    }

    private function fetchHtml(string $url): \Dom\HTMLDocument
    {
        $html = getContents($url);
        if ($html === '') {
            throwServerException('Failed to fetch ' . $url);
        }

        return parseHtmlDocument($html);
    }
}
