<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;
use function urljoin;

final class TheYeteeBridge extends BridgeAbstract
{
    public const NAME = 'TheYetee';
    public const URI = 'https://theyetee.com';
    public const DESCRIPTION = 'Fetch daily shirts from The Yetee';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 14400;

    private const string IMG_STYLE = 'display: block; max-width: 100%; height: auto;';

    public function collectData(): void
    {
        $html = getContents(self::URI);
        if ($html === '') {
            throwServerException('Failed to fetch content');
        }

        $dom = parseHtmlDocument($html);
        $scripts = $dom->querySelectorAll('script.product-data[type="application/json"]');
        if ($scripts->length === 0) {
            throwServerException('No products found');
        }

        foreach ($scripts as $script) {
            try {
                $data = Json::decode(trim($script->textContent ?? ''));
            } catch (\JsonException) {
                continue;
            }
            if (is_array($data) === false) {
                continue;
            }

            $rawTitle = $data['title'] ?? null;
            $title = is_scalar($rawTitle) === true ? (string) $rawTitle : 'Untitled';
            $author = $this->extractAuthor($data);

            $rawHandle = $data['handle'] ?? null;
            $handle = is_scalar($rawHandle) === true ? (string) $rawHandle : '';
            $uri = $handle !== '' ? urljoin(self::URI, '/products/' . $handle) : self::URI;

            $content = '';
            $images = $data['images'] ?? [];
            if (is_array($images) === true) {
                foreach ($images as $imageUrl) {
                    if (is_string($imageUrl) === true && $imageUrl !== '') {
                        $absoluteUrl = urljoin(self::URI, $imageUrl);
                        $content .= '<img src="' . e($absoluteUrl) . '" alt="' . e($title) . '" style="' . self::IMG_STYLE . '" /><br />';
                    }
                }
            }

            if ($content === '') {
                $content = '<p>' . e($title) . '</p>';
            }

            $this->items[] = [
                'title' => $title,
                'author' => $author,
                'uri' => $uri,
                'content' => $content,
                'uid' => $handle !== '' ? $uri : $title . '|' . $author,
            ];
        }

        if ($this->items === []) {
            throwServerException('No valid products found');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function extractAuthor(array $data): string
    {
        if (isset($data['vendor']) === true && is_string($data['vendor']) === true && $data['vendor'] !== '') {
            return $data['vendor'];
        }

        if (isset($data['artist']) === true && is_string($data['artist']) === true && $data['artist'] !== '') {
            return $data['artist'];
        }

        return 'Unknown';
    }
}
