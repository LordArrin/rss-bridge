<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;

final class ItchBridge extends BridgeAbstract
{
    public const NAME = 'Itch.io Devlog';
    public const URI = 'https://itch.io/';
    public const DESCRIPTION = 'Returns devlog posts from Itch.io developers or games. Supports fetching full article content and private devlogs via a server-configured token.';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    public const CONFIGURATION = [
        'token' => [
            'required' => false,
        ],
    ];

    private const array CSS = [
        'img' => 'display: block; float: none; clear: both; max-width: 1400px; max-height: 800px; width: auto; height: auto; margin: 16px 0; padding: 0;',
    ];

    private const string CACHE_PREFIX_YT_THUMBNAIL = 'yt_thumb_';

    private string $proxyProfile = 'none';

    public const PARAMETERS = [
        '' => [
            'url' => [
                'name' => 'Game URL',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'https://sad-crab.itch.io/innocent-witches',
                'title' => 'Full game URL - e.g. https://sad-crab.itch.io/innocent-witches',
            ],
            'fetch_full' => [
                'name' => 'Fetch full content',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'If checked, the bridge will fetch and parse the full article page for each post instead of using the short RSS preview.',
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => 10,
                'title' => 'Maximum number of items to return.',
            ],
        ],
        'global' => [
            'proxy_profile' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'None (fastest, no proxy)' => 'none',
                    'Trawl' => 'trawl',
                ],
                'required' => true,
                'defaultValue' => 'none',
            ],
        ],
    ];

    private function resolveToken(): string
    {
        $option = $this->getOption('token');
        if ($option !== null && $option !== '') {
            return (string) $option;
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    private function buildProxyOptions(): array
    {
        $options = [
            'cache_ttl' => 3600,
        ];

        $token = $this->resolveToken();
        if ($token !== '') {
            $options['cookies'] = [
                ['name' => 'itchio', 'value' => $token, 'domain' => '.itch.io'],
                ['name' => 'itchio_age', 'value' => '1', 'domain' => '.itch.io'],
                ['name' => 'itchio_key', 'value' => $token, 'domain' => '.itch.io'],
            ];
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function fetchHtml(string $url, array $options, string $context = ''): string
    {
        if ($this->proxyProfile === 'none') {
            $headers = [];
            $token = $this->resolveToken();
            if ($token !== '') {
                $headers = [
                    'Cookie: itchio=' . $token . '; itchio_age=1; itchio_key=' . $token,
                ];
            }

            $html = getContents($url, $headers);
        } else {
            $html = getProtectedContents($url, $this->proxyProfile, $options);
        }

        if ($html === '') {
            throwServerException('Empty response for ' . $context . ' from ' . $url);
        }

        return $html;
    }

    private function checkYouTubeThumbnail(string $videoId): string
    {
        $cacheKey = self::CACHE_PREFIX_YT_THUMBNAIL . $videoId;
        $cached = $this->loadCacheValue($cacheKey);

        if (is_string($cached) === true) {
            return $cached;
        }

        $maxResUrl = "https://img.youtube.com/vi/{$videoId}/maxresdefault.jpg";
        $fallbackUrl = "https://img.youtube.com/vi/{$videoId}/hqdefault.jpg";
        $thumbnailUrl = $fallbackUrl;

        try {
            $curlOptions = [
                CURLOPT_RANGE => 'bytes=0-0',
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 3,
            ];

            $response = getContents($maxResUrl, [], $curlOptions, true);
            $code = $response->getCode();
            if ($code >= 200 && $code < 400) {
                $thumbnailUrl = $maxResUrl;
            }
        } catch (\HttpException) {
            // Fallback to hqdefault when maxres is unavailable.
        }

        $this->saveCacheValue($cacheKey, $thumbnailUrl, 604800);

        return $thumbnailUrl;
    }

    private function processYouTubeIframes(string $html): string
    {
        $result = preg_replace_callback(
            '/<iframe[^>]*src=["\'](?:https?:)?\/\/(?:www\.)?youtube\.com\/embed\/([a-zA-Z0-9_-]+)[^"\']*["\'][^>]*>/i',
            function (array $matches): string {
                $videoId = $matches[1];
                $thumbnailUrl = $this->checkYouTubeThumbnail($videoId);
                $videoUrl = "https://www.youtube.com/watch?v={$videoId}";

                $escapedVideoUrl = e($videoUrl);
                $escapedThumbnailUrl = e($thumbnailUrl);

                $linkOpen = '<a href="' . $escapedVideoUrl . '" target="_blank" rel="noopener">';
                $img = '<img src="' . $escapedThumbnailUrl . '" style="' . self::CSS['img'] . '" alt="YouTube Video" />';
                $linkClose = '</a>';
                $linkStyle = 'display: inline-block; text-align: left; margin: 0 0 16px 0; font-size: 0.5em;';
                $textLink = '<a href="' . $escapedVideoUrl . '" target="_blank" rel="noopener" style="' . $linkStyle . '">Watch on YouTube</a>';

                return '<p>' . $linkOpen . $img . $linkClose . $textLink . '</p>';
            },
            $html
        );

        return $result ?? $html;
    }

    private function processImages(string $html): string
    {
        if ($html === '') {
            return '';
        }

        $dom = parseHtmlDocument('<div>' . $html . '</div>');

        $wrapper = $dom->querySelector('div');
        if ($wrapper === null) {
            return $html;
        }

        $this->limitImageSize($wrapper);
        $this->alignTextLeft($wrapper);

        return $wrapper->innerHTML;
    }

    private function limitImageSize(\Dom\Element $node): void
    {
        foreach ($node->querySelectorAll('img') as $img) {
            $img->removeAttribute('width');
            $img->removeAttribute('height');
            $img->setAttribute('align', 'left');
            $img->setAttribute('style', self::CSS['img']);
        }
    }

    private function alignTextLeft(\Dom\Element $node): void
    {
        foreach ($node->querySelectorAll('p, div, h1, h2, h3, h4, h5, h6') as $element) {
            $style = $element->getAttribute('style') ?? '';
            if ($style !== '') {
                $newStyle = preg_replace('/text-align\s*:\s*center\s*;?/i', '', $style);
                if (is_string($newStyle) === true && $newStyle !== $style) {
                    $newStyle = trim($newStyle);
                    if ($newStyle === '') {
                        $element->removeAttribute('style');
                    } else {
                        $element->setAttribute('style', $newStyle);
                    }
                }
            }

            $element->setAttribute('align', 'left');
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function fetchFullArticleContent(string $link, array $options): string
    {
        try {
            $html = $this->fetchHtml($link, $options, 'article');
            $dom = parseHtmlDocument($html);

            $selectors = [
                '.post_body.user_formatted.base_widget.object_text_widget_widget',
                '.post_body.user_formatted',
                '.post_body',
                '#post_body',
                'article .body',
                'main .post_content',
                'section.body',
            ];

            foreach ($selectors as $selector) {
                $postBody = $dom->querySelector($selector);
                if ($postBody !== null) {
                    return $postBody->innerHTML;
                }
            }

            return '';
        } catch (\Exception $e) {
            if ($this->logger !== null) {
                $this->logger->warning('ItchBridge: Failed to fetch full article: ' . $e->getMessage());
            }
            return '';
        }
    }

    public function collectData(): void
    {
        $url = (string) $this->getInput('url');
        $limit = (int) ($this->getInput('limit') ?? 10);
        $fetchFull = (bool) $this->getInput('fetch_full');

        $proxyInput = (string) $this->getInput('proxy_profile');
        $this->proxyProfile = $proxyInput !== '' ? $proxyInput : 'none';

        if (preg_match('/^https?:\/\/([a-z0-9-]+)\.itch\.io(?:\/([a-z0-9-]+))?/', $url, $matches) !== 1) {
            throwClientException('Invalid Itch.io URL. Please provide a valid developer or game URL.');
        }

        $developer = $matches[1];
        $game = $matches[2] ?? null;

        $rssUrl = $game !== null ? "https://{$developer}.itch.io/{$game}/devlog.rss" : "https://{$developer}.itch.io/devlog.rss";

        $options = $this->buildProxyOptions();

        try {
            $xmlString = $this->fetchHtml($rssUrl, $options, 'RSS feed');
        } catch (\Throwable $e) {
            throwServerException('Failed to fetch RSS feed from Itch.io: ' . $e->getMessage());
        }

        $parser = new \RSSBridge\FeedParser();
        try {
            $feed = $parser->parseFeed($xmlString);
        } catch (\Exception $e) {
            throwServerException('Failed to parse Itch.io RSS feed: ' . $e->getMessage());
        }

        if ($feed['items'] === []) {
            throwServerException('Failed to parse Itch.io RSS feed or feed is empty.');
        }

        $count = 0;
        foreach ($feed['items'] as $item) {
            if ($count >= $limit) {
                break;
            }

            $title = $item['title'] !== '' ? $item['title'] : 'Untitled';
            $link = $item['uri'] ?? '';
            $description = $item['content'] ?? '';
            $pubDate = $item['timestamp'] !== '' ? (int) $item['timestamp'] : time();

            $content = $description;

            if ($fetchFull === true && $link !== '') {
                $fullContent = $this->fetchFullArticleContent($link, $options);
                if ($fullContent !== '') {
                    $content = $fullContent;
                }
            }

            $content = $this->processYouTubeIframes($content);
            $content = $this->processImages($content);

            $this->items[] = [
                'title'     => $title,
                'uri'       => $link,
                'content'   => $content,
                'timestamp' => $pubDate,
                'uid'       => hash('sha256', $link),
            ];

            $count++;
        }
    }
}
