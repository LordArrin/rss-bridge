<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

final class CnHBridge extends BridgeAbstract
{
    public const NAME = 'Cyanide and Happiness';
    public const URI = 'https://explosm.net';
    public const DESCRIPTION = 'A Webcomic by Kris Wilson, Rob DenBleyker, and Dave McElfatrick';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 7200;

    private const int ITEM_LIMIT = 5;

    public function getURI(): string
    {
        return self::URI;
    }

    public function collectData(): void
    {
        $url = self::URI . '/comics/' . $this->getLatestSlug();

        for ($i = 0; $i < self::ITEM_LIMIT; $i++) {
            $result = $this->fetchComicPage($url);

            if ($result === null) {
                break;
            }

            $this->items[] = $result['item'];

            $nextUrl = $result['nextUrl'];
            if ($nextUrl === null) {
                break;
            }

            $url = $nextUrl;
        }

        if ($this->items === []) {
            throwServerException('No comics could be extracted');
        }
    }

    /**
     * @return array{item: array{uid: string, author: string, title: string, uri: string, timestamp: int|null, content: string}, nextUrl: string|null}|null
     */
    private function fetchComicPage(string $url): ?array
    {
        $htmlString = getContents($url);

        if ($htmlString === '') {
            return null;
        }

        $dom = parseHtmlDocument($htmlString);

        $item = $this->extractComicItem($dom, $url);
        if ($item === null) {
            return null;
        }

        $nextUrl = $this->extractNextUrl($dom);

        return [
            'item' => $item,
            'nextUrl' => $nextUrl,
        ];
    }

    /**
     * @return array{uid: string, author: string, title: string, uri: string, timestamp: int|null, content: string}|null
     */
    private function extractComicItem(\Dom\HTMLDocument $dom, string $url): ?array
    {
        $comicElement = $dom->querySelector('[class*=ComicImage]');
        if ($comicElement === null) {
            return null;
        }

        $authorBlocks = $comicElement->querySelectorAll('[class^=Author__Right] p');
        if (count($authorBlocks) < 2) {
            return null;
        }

        $dateText = trim((string) $authorBlocks[0]->textContent);
        $author = str_replace('by ', '', trim((string) $authorBlocks[1]->textContent));

        $imgNode = $comicElement->querySelector('img');
        $imageSrc = $imgNode?->getAttribute('src');

        if ($imageSrc === null || $imageSrc === '') {
            return null;
        }

        $safeImageSrc = htmlspecialchars($imageSrc, ENT_QUOTES, 'UTF-8');

        $timestamp = null;
        $dateNormalized = str_replace('.', '-', $dateText);
        $parsed = strtotime($dateNormalized . 'T00:00:00Z');
        if ($parsed !== false) {
            $timestamp = $parsed;
        }

        $link = explode('#', $url)[0];

        return [
            'uid' => $link,
            'author' => $author,
            'title' => $dateText,
            'uri' => $link . '#comic',
            'timestamp' => $timestamp,
            'content' => '<img src="' . $safeImageSrc . '" />',
        ];
    }

    private function extractNextUrl(\Dom\HTMLDocument $dom): ?string
    {
        $href = $dom->querySelector('[class*=ComicSelector] > a')?->getAttribute('href');

        if ($href === null || $href === '') {
            return null;
        }

        return self::URI . $href;
    }

    private function getLatestSlug(): string
    {
        $htmlString = getContents(self::URI);
        if ($htmlString === '') {
            throwServerException('Could not fetch Explosm homepage');
        }

        $dom = parseHtmlDocument($htmlString);
        $script = $dom->querySelector('script#__NEXT_DATA__');
        if ($script === null) {
            throwServerException('Could not find latest Explosm comic');
        }

        $data = Json::decode($script->textContent ?? '');
        if (is_array($data) === false) {
            throwServerException('Invalid JSON in __NEXT_DATA__');
        }

        $urqlState = $data['props']['pageProps']['urqlState'] ?? [];
        if (is_array($urqlState) === false) {
            throwServerException('Could not find latest Explosm comic');
        }

        foreach ($urqlState as $entry) {
            if (is_array($entry) === false) {
                continue;
            }

            $entryData = $entry['data'] ?? null;
            if (is_string($entryData) === false || $entryData === '') {
                continue;
            }

            $parsed = Json::decode($entryData);
            if (is_array($parsed) === false) {
                continue;
            }

            $slug = $parsed['latest'][0]['slug'] ?? null;
            if (is_string($slug) === true && $slug !== '') {
                return $slug;
            }
        }

        throwServerException('Could not find latest Explosm comic');
    }
}
