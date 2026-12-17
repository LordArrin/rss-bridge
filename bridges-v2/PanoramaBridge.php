<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function strip_invisible_unicode;
use function urljoin;

final class PanoramaBridge extends BridgeAbstract
{
    public const NAME = 'IA Panorama';
    public const URI = 'https://panorama.pub';
    public const DESCRIPTION = 'News feed of the Russian satirical information agency "Panorama"';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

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
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to panorama.pub media. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    private const int REQUEST_DELAY_US = 800000;
    private const int ARTICLE_CACHE_TTL = 86400;
    private const string DATE_FORMAT = 'd-m-Y';
    private const int FETCH_DAYS_BACK = 1;
    private const string DEFAULT_AUTHOR = 'IA Panorama';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    public function collectData(): void
    {
        $dates = $this->getDatesToFetch();
        $processedUris = [];

        foreach ($dates as $date) {
            $url = self::URI . '/news/' . $date;

            try {
                $html = $this->fetchHtml($url);
            } catch (\Exception $e) {
                if ($this->logger !== null) {
                    $this->logger->warning(sprintf('PanoramaBridge: failed to fetch %s: %s', $url, $e->getMessage()));
                }
                continue;
            }

            $cards = $html->querySelectorAll('a.flex-col');

            foreach ($cards as $card) {
                $href = $card->getAttribute('href');
                if ($href === null) {
                    continue;
                }

                $uri = urljoin(self::URI, $href);
                $path = parse_url($uri, PHP_URL_PATH);
                if ($path === false) {
                    $path = null;
                }

                if ($this->isValidNewsUri($path, $processedUris) === false) {
                    continue;
                }

                $processedUris[] = $uri;

                $item = $this->processNewsCard($card, $uri);

                if ($item !== null) {
                    $this->items[] = $item;
                }

                usleep(self::REQUEST_DELAY_US + random_int(0, 200000));
            }

            usleep(self::REQUEST_DELAY_US);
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

    private function fetchHtml(string $url): \Dom\HTMLDocument
    {
        $html = $this->fetchContents($url);
        if ($html === '') {
            throw new \Exception(sprintf('Failed to fetch %s', $url));
        }

        return parseHtmlDocument($html);
    }

    private function fetchHtmlCached(string $url, int $ttl): ?\Dom\HTMLDocument
    {
        $cacheKey = 'panorama_article_' . md5($url);
        $cachedHtml = $this->loadCacheValue($cacheKey);

        if ($cachedHtml === null) {
            try {
                $htmlString = $this->fetchContents($url);
                if ($htmlString !== '') {
                    $this->saveCacheValue($cacheKey, $htmlString, $ttl);
                    $cachedHtml = $htmlString;
                }
            } catch (\Exception $e) {
                if ($this->logger !== null) {
                    $this->logger->warning(sprintf('PanoramaBridge: cached fetch failed for %s: %s', $url, $e->getMessage()));
                }
                return null;
            }
        }

        if (is_string($cachedHtml) === false || $cachedHtml === '') {
            return null;
        }

        return parseHtmlDocument($cachedHtml);
    }

    /**
     * @return list<string>
     */
    private function getDatesToFetch(): array
    {
        $tzString = date_default_timezone_get();
        $timezone = new \DateTimeZone($tzString);
        $dates = [];

        $current = new \DateTime('now', $timezone);
        for ($i = 0; $i <= self::FETCH_DAYS_BACK; $i++) {
            $dates[] = $current->format(self::DATE_FORMAT);
            $current->modify('-1 day');
        }

        return $dates;
    }

    /**
     * @param list<string> $processedUris
     */
    private function isValidNewsUri(?string $path, array $processedUris): bool
    {
        if ($path === null) {
            return false;
        }

        if (preg_match('/^\/news\/\d{2}-\d{2}-\d{4}$/', $path) === 1) {
            return false;
        }

        if ($path === '/news' || $path === '/news/') {
            return false;
        }

        if (in_array($path, $processedUris, true) === true) {
            return false;
        }

        return true;
    }

    /**
     * @return array{uri: string, uid: string, title: string, timestamp: int, author: string, content: string}|null
     */
    private function processNewsCard(\Dom\Element $card, string $uri): ?array
    {
        $previewTitle = $this->extractPreviewTitle($card);
        $previewImage = $this->extractPreviewImage($card);

        $articleHTML = $this->fetchHtmlCached($uri, self::ARTICLE_CACHE_TTL);
        if ($articleHTML === null) {
            return null;
        }

        return [
            'uri' => $uri,
            'uid' => $uri,
            'title' => $this->extractTitle($articleHTML, $previewTitle),
            'timestamp' => $this->extractTimestamp($articleHTML),
            'author' => $this->extractAuthor($articleHTML),
            'content' => $this->buildFinalContent(
                $this->extractImage($articleHTML, $previewImage),
                $this->extractContent($articleHTML, $previewTitle),
                $this->extractTitle($articleHTML, $previewTitle)
            ),
        ];
    }

    private function extractPreviewTitle(\Dom\Element $card): string
    {
        $titleDiv = $card->querySelector('div.font-semibold');
        return $titleDiv !== null ? trim($titleDiv->textContent ?? '') : '';
    }

    private function extractPreviewImage(\Dom\Element $card): string
    {
        $imgTag = $card->querySelector('img');
        if ($imgTag === null) {
            return '';
        }

        $src = $imgTag->getAttribute('src') ?? '';
        return $src !== '' ? $this->normalizeUrl($src) : '';
    }

    private function extractTitle(\Dom\HTMLDocument $articleHTML, string $fallbackTitle): string
    {
        $h1 = $articleHTML->querySelector('h1[itemprop="headline"]');
        if ($h1 !== null) {
            return trim($h1->textContent ?? '');
        }

        $ogTitle = $articleHTML->querySelector('meta[property="og:title"]');
        if ($ogTitle !== null) {
            $content = $ogTitle->getAttribute('content') ?? '';
            return $content !== '' ? trim($content) : $fallbackTitle;
        }

        return $fallbackTitle;
    }

    private function extractTimestamp(\Dom\HTMLDocument $articleHTML): int
    {
        $publishedTime = $articleHTML->querySelector('meta[property="article:published_time"]');
        if ($publishedTime !== null) {
            $content = $publishedTime->getAttribute('content') ?? '';
            if ($content !== '') {
                $timestamp = strtotime($content);
                if ($timestamp !== false) {
                    return $timestamp;
                }
            }
        }

        return time();
    }

    private function extractAuthor(\Dom\HTMLDocument $articleHTML): string
    {
        $authorTag = $articleHTML->querySelector('meta[property="article:author"]');
        if ($authorTag !== null) {
            $content = $authorTag->getAttribute('content') ?? '';
            return $content !== '' ? $content : self::DEFAULT_AUTHOR;
        }

        return self::DEFAULT_AUTHOR;
    }

    private function extractImage(\Dom\HTMLDocument $articleHTML, string $fallbackImage): string
    {
        $ogImage = $articleHTML->querySelector('meta[property="og:image"]');
        if ($ogImage !== null) {
            $content = $ogImage->getAttribute('content') ?? '';
            if ($content !== '') {
                $imageUrl = trim($content);
                if ($imageUrl !== '') {
                    return $this->normalizeUrl($imageUrl);
                }
            }
        }

        return $this->normalizeUrl($fallbackImage);
    }

    private function normalizeUrl(string $url): string
    {
        if (str_starts_with($url, '//') === true) {
            return 'https:' . $url;
        }

        return $url;
    }

    private function extractContent(\Dom\HTMLDocument $articleHTML, string $fallbackDescription): string
    {
        $contentElem = $articleHTML->querySelector('div[itemprop="articleBody"]');
        $contentElem ??= $articleHTML->querySelector('.entry-contents');

        if ($contentElem !== null) {
            $junkSelectors = [
                'script',
                'style',
                'div[id*="yandex_rtb"]',
                '.sharethis-inline-share-buttons',
                '.alert',
            ];

            foreach ($contentElem->querySelectorAll(implode(',', $junkSelectors)) as $junk) {
                $junk->remove();
            }

            if ($this->shouldEmbedImages() === true) {
                foreach ($contentElem->querySelectorAll('img[src]') as $img) {
                    $src = $img->getAttribute('src') ?? '';
                    if ($src !== '' && str_starts_with($src, 'data:') === false) {
                        $img->setAttribute('src', $this->embedImage(urljoin(self::URI, $src)));
                    }
                }
            }

            return break_annoying_html_tags($contentElem->innerHTML, true);
        }

        $ogDesc = $articleHTML->querySelector('meta[property="og:description"]');
        if ($ogDesc !== null) {
            $content = $ogDesc->getAttribute('content') ?? '';
            if ($content !== '') {
                $description = trim($content);
                if ($description !== '') {
                    return '<p><em>' . e($description) . '</em></p>';
                }
            }
        }

        return '<p><em>' . e($fallbackDescription) . '</em></p>';
    }

    private function buildFinalContent(string $imageUrl, string $content, string $title): string
    {
        $finalContent = '';

        if ($imageUrl !== '') {
            if ($this->shouldEmbedImages() === true) {
                $imageUrl = $this->embedImage($imageUrl);
            }

            $finalContent .= sprintf(
                '<figure><img src="%s" alt="%s" /></figure><br/>',
                e($imageUrl),
                e(strip_invisible_unicode($title))
            );
        }

        $finalContent .= $content;

        return $finalContent;
    }
}
