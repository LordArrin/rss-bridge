<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

use function handleYoutube;
use function urljoin;

final class CaschyBridge extends FeedExpander
{
    public const NAME = 'Caschys Blog';
    public const URI = 'https://stadt-bremerhaven.de/';
    public const DESCRIPTION = 'Returns the full articles instead of only the intro';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 1800;

    private const int DEFAULT_LIMIT = 5;
    private const int ARTICLE_CACHE_TTL = 86400;

    public const PARAMETERS = [
        '' => [
            'category' => [
                'name' => 'Category',
                'type' => 'list',
                'values' => [
                    'Alle News' => 'https://stadt-bremerhaven.de/feed/',
                ],
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'required' => false,
                'title' => 'Specify number of full articles to return',
                'defaultValue' => self::DEFAULT_LIMIT,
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
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to stadt-bremerhaven.de media. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    public function collectData(): void
    {
        $limit = (int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT);
        if ($limit <= 0) {
            $limit = self::DEFAULT_LIMIT;
        }

        $this->collectExpandableDatas((string) $this->getInput('category'), $limit);
    }

    protected function parseItem(array $item): array
    {
        $uri = (string) ($item['uri'] ?? '');
        if (str_starts_with($uri, self::URI) === false) {
            return $item;
        }

        $cacheKey = 'article_' . md5($uri);
        $html = $this->loadCacheValue($cacheKey);
        if (is_string($html) === false || $html === '') {
            $html = $this->fetchContents($uri, [], self::ARTICLE_CACHE_TTL);
            if ($html === '') {
                throwServerException('Empty response from ' . $uri);
            }
            $this->saveCacheValue($cacheKey, $html, self::ARTICLE_CACHE_TTL);
        }

        $article = parseHtmlDocument($html);
        $this->convertRelativeToAbsoluteLinks($article, $uri);

        return $this->addArticleToItem($item, $article);
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function addArticleToItem(array $item, \Dom\HTMLDocument $article): array
    {
        foreach ($article->querySelectorAll('div.aawp, p.aawp-disclaimer, iframe.wp-embedded-content, div.wp-embed, p.wp-caption-text, script, .cb-bookmark-container, div.cb-topic-box') as $element) {
            $element->remove();
        }

        foreach ($article->querySelectorAll('.video-container') as $ytvideo) {
            $inner = $ytvideo->innerHTML;
            if (str_contains($inner, 'youtube.com') === true) {
                $ytResult = handleYoutube($inner);
                if ($ytResult !== '') {
                    $ytvideo->innerHTML = $ytResult;
                }
            }
        }

        $categories = [];
        foreach ($article->querySelectorAll('div.post-category a') as $category) {
            $name = trim($category->textContent ?? '');
            if ($name !== '') {
                $categories[] = $name;
            }
        }
        if ($categories !== []) {
            $item['categories'] = $categories;
        }

        $content = $article->querySelector('div.entry-inner');
        if ($content !== null) {
            if ($this->shouldEmbedImages() === true) {
                foreach ($content->querySelectorAll('img[src]') as $img) {
                    $src = $img->getAttribute('src') ?? '';
                    if ($src === '' || str_starts_with($src, 'data:') === true) {
                        continue;
                    }
                    $img->setAttribute('src', $this->embedImage($src));
                    $img->removeAttribute('srcset');
                    $img->removeAttribute('sizes');
                }
            }
            $item['content'] = $content->innerHTML;
        }

        return $item;
    }

    private function convertRelativeToAbsoluteLinks(\Dom\HTMLDocument $dom, string $baseUrl): void
    {
        foreach ($dom->querySelectorAll('a[href], img[src], iframe[src], video[src], audio[src], source[src]') as $element) {
            $attribute = $element->localName === 'a' ? 'href' : 'src';
            $value = $element->getAttribute($attribute);
            if ($value === null || $value === '') {
                continue;
            }
            $absoluteUrl = urljoin($baseUrl, $value);
            if ($absoluteUrl !== null && $absoluteUrl !== '') {
                $element->setAttribute($attribute, $absoluteUrl);
            }
        }

        foreach ($dom->querySelectorAll('img[data-src]') as $img) {
            $src = $img->getAttribute('src') ?? '';
            if ($src !== '' && str_starts_with($src, 'data:') === false) {
                continue;
            }
            $dataSrc = $img->getAttribute('data-src') ?? '';
            if ($dataSrc === '') {
                continue;
            }
            $absoluteUrl = urljoin($baseUrl, $dataSrc);
            if ($absoluteUrl !== null && $absoluteUrl !== '') {
                $img->setAttribute('src', $absoluteUrl);
            }
        }
    }
}
