<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function html_find_seo_metadata;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class DevToBridge extends BridgeAbstract
{
    public const NAME = 'DEV.to';
    public const URI = 'https://dev.to/';
    public const DESCRIPTION = 'Top posts and trending guides from DEV.to community';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const int API_CACHE_TTL = 300;
    private const int ARTICLE_CACHE_TTL = 86400;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    /** Code-block chrome and icons stripped from the article body. */
    private const array STRIP_SELECTORS = [
        '.highlight__panel',
        '.js-fullscreen-code-action',
        '.highlight__panel-action',
        '.crayons-icon',
        '.js-actions-panel',
        'button[class*="highlight"]',
        'div[class*="panel"][class*="action"]',
    ];

    public const PARAMETERS = [
        'Top Posts' => [
            'period' => [
                'name' => 'Time Period',
                'type' => 'list',
                'values' => [
                    'Week' => 'week',
                    'Month' => 'month',
                    'Year' => 'year',
                    'All Time' => 'infinity',
                ],
                'defaultValue' => 'week',
            ],
            'limit' => [
                'name' => 'Number of Posts',
                'type' => 'number',
                'defaultValue' => 15,
            ],
        ],
        'Trending Guides' => [
            'limit' => [
                'name' => 'Number of Guides',
                'type' => 'number',
                'defaultValue' => 10,
            ],
        ],
        'global' => [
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
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to media2.dev.to. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    public function collectData(): void
    {
        if ($this->queriedContext === 'Top Posts') {
            $this->collectTopPosts();
        } else {
            $this->collectGuides();
        }

        if ($this->items === []) {
            throwServerException('No items found. The site structure may have changed.');
        }
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['cf'], true) === true ? $profile : self::DEFAULT_PROXY_PROFILE;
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

    private function fetchDom(string $url, int $cacheTtl = self::CACHE_TIMEOUT): \Dom\HTMLDocument
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getSimpleHTMLDOM($url);
        }

        return getProtectedSimpleHTMLDOM($url, $profile, [
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => $cacheTtl,
        ]);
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

    private function cleanArticleContent(string $html, string $baseUrl): string
    {
        if ($html === '') {
            return '';
        }

        try {
            $dom = parseHtmlDocument($html);
        } catch (\Throwable $e) {
            // Best-effort normalization: fall back to the raw fragment, but log it.
            $this->logger?->info('devto: could not parse article fragment: ' . $e->getMessage());
            return $html;
        }

        foreach ($dom->querySelectorAll('img[src], a[href]') as $element) {
            $attribute = $element->localName === 'img' ? 'src' : 'href';
            $value = $element->getAttribute($attribute) ?? '';
            if ($value !== '') {
                $element->setAttribute($attribute, urljoin($baseUrl, $value));
            }
        }

        if ($this->shouldEmbedImages() === true) {
            foreach ($dom->querySelectorAll('img[src]') as $img) {
                $src = $img->getAttribute('src') ?? '';
                if ($src === '' || str_starts_with($src, 'data:') === true) {
                    continue;
                }
                $img->setAttribute('src', $this->embedImage($src));
            }
        }

        foreach (self::STRIP_SELECTORS as $selector) {
            foreach ($dom->querySelectorAll($selector) as $element) {
                $element->remove();
            }
        }

        $body = $dom->querySelector('body');
        if ($body !== null) {
            $cleanedHtml = $body->innerHTML;
        } else {
            $root = $dom->documentElement;
            $cleanedHtml = $root !== null ? $root->innerHTML : $html;
        }

        return break_annoying_html_tags($cleanedHtml, true);
    }

    private function collectTopPosts(): void
    {
        $period = (string) ($this->getInput('period') ?? 'week');
        $limit = (int) ($this->getInput('limit') ?? 15);

        $interval = match ($period) {
            'week' => '-7 days',
            'month' => '-1 month',
            'year' => '-1 year',
            default => '-5 years',
        };
        $date = new \DateTime();
        $date->modify($interval);

        $apiUrl = sprintf(
            'https://dev.to/search/feed_content?per_page=%d&sort_by=public_reactions_count&sort_direction=desc&approved=&class_name=Article&published_at[gte]=%s',
            $limit,
            urlencode($date->format('Y-m-d\TH:i:s.v\Z'))
        );

        $cacheKey = 'devto_api_' . md5($apiUrl);
        $success = false;
        $cached = apcu_fetch($cacheKey, $success);
        $json = $success === true && is_string($cached) === true ? $cached : '';

        if ($json === '') {
            $json = $this->fetchContents($apiUrl, ['Accept: application/json'], self::API_CACHE_TTL);
            if ($json !== '') {
                apcu_store($cacheKey, $json, self::API_CACHE_TTL);
            }
        }

        try {
            $data = Json::decode($json);
        } catch (\JsonException $e) {
            throwServerException('Invalid JSON from DEV.to API: ' . $e->getMessage());
        }

        if (is_array($data) === false || isset($data['result']) === false || is_array($data['result']) === false) {
            throwServerException('Invalid API response structure');
        }

        foreach ($data['result'] as $item) {
            if (is_array($item) === false) {
                continue;
            }

            $path = (string) ($item['path'] ?? '');
            if ($path === '') {
                continue;
            }
            $articleUrl = 'https://dev.to' . $path;

            try {
                $articleDom = $this->fetchDom($articleUrl, self::ARTICLE_CACHE_TTL);
            } catch (\Throwable $e) {
                $this->logger?->info('devto: could not fetch article ' . $articleUrl . ': ' . $e->getMessage());
                continue;
            }

            $bodyEl = $articleDom->querySelector('.crayons-article__body');
            $content = $this->cleanArticleContent($bodyEl->innerHTML ?? '', $articleUrl);

            $metadata = html_find_seo_metadata($articleDom->saveHtml());
            $seoTimestamp = $metadata['timestamp'] ?? null;

            $publishedAtInt = isset($item['published_at_int']) === true ? (int) $item['published_at_int'] : time();
            $authorName = $item['user']['name'] ?? null;

            $categories = [];
            if (isset($item['tag_list']) === true && is_array($item['tag_list']) === true) {
                foreach ($item['tag_list'] as $tag) {
                    if (is_string($tag) === true && $tag !== '') {
                        $categories[] = $tag;
                    }
                }
            }

            $this->items[] = [
                'title' => (string) ($item['title'] ?? 'Untitled'),
                'uri' => $articleUrl,
                'content' => $content,
                'timestamp' => is_int($seoTimestamp) === true ? $seoTimestamp : $publishedAtInt,
                'author' => is_string($authorName) === true ? $authorName : null,
                'categories' => $categories,
                'uid' => $articleUrl,
            ];
        }
    }

    private function collectGuides(): void
    {
        $limit = (int) ($this->getInput('limit') ?? 10);

        $dom = $this->fetchDom(self::URI);

        $count = 0;
        foreach ($dom->querySelectorAll('.widget-link-list .crayons-link--contentful') as $link) {
            if ($count >= $limit) {
                break;
            }

            $href = $link->getAttribute('href');
            if ($href === null || $href === '/') {
                continue;
            }

            $guideUrl = urljoin(self::URI, $href);
            if ($guideUrl === '') {
                continue;
            }

            $title = trim($link->textContent ?? '');
            if ($title === '') {
                continue;
            }

            try {
                $guideDom = $this->fetchDom($guideUrl, self::ARTICLE_CACHE_TTL);
            } catch (\Throwable $e) {
                $this->logger?->info('devto: could not fetch guide ' . $guideUrl . ': ' . $e->getMessage());
                continue;
            }

            $bodyEl = $guideDom->querySelector('.crayons-article__body');
            $content = $this->cleanArticleContent($bodyEl->innerHTML ?? '', $guideUrl);

            $authorEl = $guideDom->querySelector('.crayons-article__header__meta .fw-bold');
            $authorName = $authorEl !== null ? trim($authorEl->textContent ?? '') : null;

            $tags = [];
            foreach ($guideDom->querySelectorAll('.spec__tags .crayons-tag') as $tag) {
                $tagText = trim($tag->textContent ?? '');
                if ($tagText !== '') {
                    $tags[] = ltrim($tagText, '#');
                }
            }

            $timestamp = null;
            $dateStr = $guideDom->querySelector('time[datetime]')?->getAttribute('datetime');
            if ($dateStr !== null) {
                $parsedTime = strtotime($dateStr);
                if ($parsedTime !== false) {
                    $timestamp = $parsedTime;
                }
            }

            $this->items[] = [
                'title' => $title,
                'uri' => $guideUrl,
                'content' => $content,
                'timestamp' => $timestamp ?? time(),
                'author' => $authorName,
                'categories' => $tags,
                'uid' => $guideUrl,
            ];

            $count++;
        }
    }
}
