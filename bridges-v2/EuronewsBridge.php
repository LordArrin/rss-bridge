<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function e;
use function handleYoutube;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class EuronewsBridge extends BridgeAbstract
{
    public const NAME = 'Euronews';
    public const URI = 'https://www.euronews.com/';
    public const CACHE_TIMEOUT = 900;
    public const DESCRIPTION = 'Return articles from the "Just In" feed of Euronews.';
    public const MAINTAINER = 'No maintainer';

    /** Related-content widgets stripped from the article DOM. */
    private const array RELATED_SELECTORS = [
        '.c-widget-related',
        '.c-widget-related__article',
    ];

    /**
     * Advertising blocks
     */
    private const array AD_SELECTORS = [
        '.c-ad',
        '.c-ad__adzone',
        '.c-ad__placeholder',
        '.advertising',
        '.adzone-block',
        '[data-ad-id]',
        '[data-ad-type]',
    ];

    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    public const PARAMETERS = [
        '' => [
            'lang' => [
                'name' => 'Language',
                'type' => 'list',
                'defaultValue' => 'www.euronews.com',
                'values' => [
                    'English' => 'www.euronews.com',
                    'French' => 'fr.euronews.com',
                    'German' => 'de.euronews.com',
                    'Italian' => 'it.euronews.com',
                    'Spanish' => 'es.euronews.com',
                    'Portuguese' => 'pt.euronews.com',
                    'Russian' => 'ru.euronews.com',
                    'Turkish' => 'tr.euronews.com',
                    'Greek' => 'gr.euronews.com',
                    'Hungarian' => 'hu.euronews.com',
                    'Persian' => 'per.euronews.com',
                    'Arabic' => 'arabic.euronews.com',
                ],
            ],
            'limit' => [
                'name' => 'Limit of items per feed',
                'required' => true,
                'type' => 'number',
                'defaultValue' => 10,
                'title' => 'Maximum number of returned feed items. Maximum 20, default 10',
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
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to euronews.com media. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    public function collectData(): void
    {
        $limit = (int) ($this->getInput('limit') ?? 10);
        $limit = clamp($limit, 1, 20);

        $lang = (string) ($this->getInput('lang') ?? 'www.euronews.com');

        $rootUrl = 'https://' . $lang;
        $url = $rootUrl . '/api/timeline.json?limit=' . $limit;

        try {
            $data = Json::decode($this->fetchContents($url, ['Accept: application/json']));
        } catch (\JsonException $e) {
            throwServerException('Invalid JSON from Euronews API: ' . $e->getMessage());
        }

        if (is_array($data) === false) {
            throwServerException('Unexpected Euronews API response structure');
        }

        foreach ($data as $datum) {
            if (is_array($datum) === false) {
                continue;
            }

            $path = (string) ($datum['path'] ?? '');
            if ($path === '') {
                continue;
            }

            $datumUri = $rootUrl . $path;
            $urlDatum = $this->getItemContent($datumUri);

            $categories = [];
            if (isset($datum['program']['title']) === true) {
                $categories[] = (string) $datum['program']['title'];
            }
            if (isset($datum['label']['title']) === true) {
                $categories[] = (string) $datum['label']['title'];
            }
            if (isset($datum['themes']) === true && is_array($datum['themes']) === true) {
                foreach ($datum['themes'] as $theme) {
                    if (is_array($theme) === true && isset($theme['title']) === true) {
                        $categories[] = (string) $theme['title'];
                    }
                }
            }

            $uid = (string) ($datum['id'] ?? '');
            if ($uid === '') {
                $uid = $datumUri;
            }

            $content = $urlDatum['content'];
            if ($content === '' && isset($datum['leadin']) === true && is_string($datum['leadin']) === true) {
                $content = '<p>' . e($datum['leadin']) . '</p>';
            }

            $item = [
                'uri' => $datumUri,
                'title' => (string) ($datum['title'] ?? ''),
                'uid' => $uid,
                'content' => $content,
                'author' => $urlDatum['author'],
                'enclosures' => $urlDatum['enclosures'],
                'categories' => array_values(array_unique($categories)),
            ];

            $publishedAt = $datum['publishedAt'] ?? null;
            if (is_int($publishedAt) === true) {
                $item['timestamp'] = $publishedAt;
            } elseif (is_string($publishedAt) === true) {
                $parsed = strtotime($publishedAt);
                if ($parsed !== false) {
                    $item['timestamp'] = $parsed;
                }
            }

            $this->items[] = $item;
        }

        if ($this->items === []) {
            throwServerException('No articles found in the Euronews "Just In" feed');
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

    /**
     * @return array{author: string, content: string, enclosures: list<string>}
     */
    private function getItemContent(string $url): array
    {
        try {
            $dom = parseHtmlDocument($this->fetchContents($url));
        } catch (\Throwable $e) {
            // Best-effort boundary: degrade to a link-only item, but log the failure.
            $this->logger?->warning('Euronews: article fetch/parse failed for ' . $url . ': ' . $e->getMessage());
            return ['author' => 'Euronews', 'content' => '', 'enclosures' => []];
        }

        $author = 'Euronews';
        $content = '';
        $enclosures = [];

        foreach ($dom->querySelectorAll('script[type="application/ld+json"]') as $jsonLdScript) {
            try {
                $jsonData = Json::decode($jsonLdScript->textContent ?? '');
            } catch (\JsonException) {
                // Malformed JSON-LD block: skip it and try the next one.
                continue;
            }

            if (is_array($jsonData) === false) {
                continue;
            }

            if (isset($jsonData['@graph']) === false || is_array($jsonData['@graph']) === false) {
                continue;
            }

            foreach ($jsonData['@graph'] as $graphItem) {
                if (is_array($graphItem) === false) {
                    continue;
                }

                $itemType = $graphItem['@type'] ?? '';
                if ($itemType !== 'NewsArticle') {
                    continue;
                }

                if (isset($graphItem['author']) === true) {
                    if (is_array($graphItem['author']) === true) {
                        $authorNames = [];
                        foreach ($graphItem['author'] as $authorEntry) {
                            if (is_array($authorEntry) === true && isset($authorEntry['name']) === true) {
                                $authorNames[] = (string) $authorEntry['name'];
                            }
                        }
                        if ($authorNames !== []) {
                            $author = implode(', ', $authorNames);
                        }
                    } elseif (isset($graphItem['author']['name']) === true) {
                        $author = (string) $graphItem['author']['name'];
                    }
                }

                if (isset($graphItem['image']) === true) {
                    $imageUrl = $graphItem['image']['url'] ?? '';
                    $imageCaption = $graphItem['image']['caption'] ?? '';
                    if (is_string($imageUrl) === true && $imageUrl !== '') {
                        $leadSrc = urljoin($url, $imageUrl);
                        if ($this->shouldEmbedImages() === true) {
                            $leadSrc = $this->embedImage($leadSrc);
                        }
                        $content .= '<figure>';
                        $content .= '<img src="' . e($leadSrc) . '">';
                        if (is_string($imageCaption) === true && $imageCaption !== '') {
                            $content .= '<figcaption>' . e($imageCaption) . '</figcaption>';
                        }
                        $content .= '</figure><br>';
                    }
                }

                $videoUrl = $graphItem['video']['contentUrl'] ?? null;
                if (is_string($videoUrl) === true && $videoUrl !== '') {
                    $enclosures[] = $videoUrl;
                }
            }
        }

        $this->stripBlocks($dom);

        $summary = $dom->querySelector('.c-article-summary');
        if ($summary !== null) {
            $summaryText = trim($summary->textContent ?? '');
            if ($summaryText !== '') {
                $content .= '<p><em>' . e($summaryText) . '</em></p>';
            }
        }

        $articleContent = $dom->querySelector('.js-article-content.c-article-content');
        $articleContent ??= $dom->querySelector('.js-article-content');
        $articleContent ??= $dom->querySelector('.c-article-content');
        $articleContent ??= $dom->querySelector('[class*="article-content"]');

        if ($articleContent !== null) {
            foreach ($articleContent->querySelectorAll('img[src], a[href]') as $element) {
                $attribute = $element->localName === 'img' ? 'src' : 'href';
                $value = $element->getAttribute($attribute) ?? '';
                if ($value !== '') {
                    $resolved = urljoin($url, $value);
                    if ($attribute === 'src' && $this->shouldEmbedImages() === true && str_starts_with($resolved, 'data:') === false) {
                        $resolved = $this->embedImage($resolved);
                    }
                    $element->setAttribute($attribute, $resolved);
                }
            }

            $articleHtml = break_annoying_html_tags($articleContent->innerHTML, true);
            if ($articleHtml !== '') {
                $content .= $articleHtml;
            }
        } else {
            // Fallback for video articles without a text body.
            $image = $dom->querySelector('.c-article-media__img');
            if ($image !== null) {
                $imgSrc = $image->getAttribute('src') ?? '';
                if ($imgSrc !== '') {
                    $fallbackSrc = urljoin($url, $imgSrc);
                    if ($this->shouldEmbedImages() === true) {
                        $fallbackSrc = $this->embedImage($fallbackSrc);
                    }
                    $content .= '<figure>';
                    $content .= '<img src="' . e($fallbackSrc) . '">';
                    $content .= '</figure><br>';
                }
            }

            $description = $dom->querySelector('.m-object__description');
            if ($description !== null) {
                $descText = trim($description->textContent ?? '');
                if ($descText !== '') {
                    $content .= '<div>' . e($descText) . '</div>';
                }
            }

            $playerDiv = $dom->querySelector('.dmPlayer');
            if ($playerDiv !== null) {
                $videoId = $playerDiv->getAttribute('data-video-id') ?? '';
                if ($videoId !== '') {
                    $videoUrl = 'https://www.dailymotion.com/video/' . $videoId;
                    $content .= '<a href="' . e($videoUrl) . '">' . e($videoUrl) . '</a>';
                }
            }

            $playerDiv = $dom->querySelector('.js-player-pfp');
            if ($playerDiv !== null) {
                $videoId = $playerDiv->getAttribute('data-video-id') ?? '';
                if ($videoId !== '') {
                    $content .= handleYoutube($videoId);
                }
            }
        }

        return [
            'author' => $author,
            'content' => $content,
            'enclosures' => $enclosures,
        ];
    }

    /**
     * Remove related-content widgets and ad blocks before extracting article HTML.
     */
    private function stripBlocks(\Dom\HTMLDocument $dom): void
    {
        foreach ([...self::RELATED_SELECTORS, ...self::AD_SELECTORS] as $selector) {
            foreach ($dom->querySelectorAll($selector) as $node) {
                $wrapper = $node->parentElement;
                $node->remove();

                if ($wrapper === null || $wrapper->localName !== 'div') {
                    continue;
                }
                if ($wrapper->children->length !== 0 || trim($wrapper->textContent ?? '') !== '') {
                    continue;
                }
                if (str_contains($wrapper->getAttribute('class') ?? '', 'article-content') === true) {
                    continue;
                }
                $wrapper->remove();
            }
        }
    }
}
