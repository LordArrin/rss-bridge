<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use Dom\HTMLDocument;
use Dom\Element;
use Dom\Node;
use RSSBridge\BridgeAbstract;

use function media_embed_parse_size;
use function media_embed_url_to_data_uri;

final class AlternativesEconomiquesBlogsBridge extends BridgeAbstract
{
    public const NAME = "Les blogs d'Alternatives Economiques";
    public const URI = 'https://blogs.alternatives-economiques.fr/';
    public const DESCRIPTION = 'Returns the newest articles';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 4800;

    public const string FAVICON = 'https://www.alternatives-economiques.fr/themes/custom/front/favicon.ico';

    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    public const PARAMETERS = [
        [
            'blogname' => [
                'name' => 'Blog Name',
                'type' => 'text',
                'exampleValue' => 'eco-presidentielle',
                'required' => true,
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
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to alternatives-economiques.fr media. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    public function getName(): string
    {
        $blogname = $this->getInput('blogname');
        if (is_string($blogname) === true && $blogname !== '') {
            return $blogname . ' - ' . self::NAME;
        }
        return parent::getName();
    }

    public function getURI(): string
    {
        $blogname = $this->getInput('blogname');
        if (is_string($blogname) === true && $blogname !== '') {
            return self::URI . urlencode($blogname) . '/';
        }
        return self::URI;
    }

    public function getIcon(): string
    {
        return self::FAVICON;
    }

    public function collectData(): void
    {
        $blogname = (string) ($this->getInput('blogname') ?? '');
        if ($blogname === '') {
            throwClientException('Blog name is required');
        }

        $baseUrl = self::URI . urlencode($blogname) . '/';

        try {
            $html = $this->fetchContents($baseUrl);
        } catch (\HttpException $e) {
            throwServerException('Failed to fetch blog page: ' . $e->getMessage());
        }

        $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $articles = $dom->querySelectorAll('article');

        foreach ($articles as $article) {
            $item = $this->processArticle($article, $baseUrl);
            if ($item !== null) {
                $this->items[] = $item;
            }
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
     * @return array{uri: string, title: string, author: string, timestamp: int, content: string}|null
     */
    private function processArticle(Element $article, string $baseUrl): ?array
    {
        $titleElement = $article->querySelector('h2');
        if ($titleElement === null) {
            return null;
        }
        $title = trim($titleElement->textContent ?? '');
        if ($title === '') {
            return null;
        }

        $linkElement = $article->querySelector('a');
        $href = $linkElement?->getAttribute('href') ?? '';
        if ($href === '') {
            return null;
        }
        $url = $this->resolveUrl($baseUrl, $href);

        $timeElement = $article->querySelector('time');
        $timestamp = time();
        if ($timeElement !== null) {
            $dateStr = trim($timeElement->textContent ?? '');
            $publishedDate = \DateTime::createFromFormat('d/m/Y', $dateStr);
            if ($publishedDate !== false) {
                $publishedDate->setTime(0, 0, 0, 0);
                $timestamp = $publishedDate->getTimestamp();
            }
        }

        $authorElement = $article->querySelector('.o-infos__author');
        $author = '';
        if ($authorElement !== null) {
            $author = trim($authorElement->textContent ?? '');
        }

        // Do NOT inject a <meta> tag into the body: feed readers render it as text.
        $contentHtml = '';
        try {
            $articleHtml = $this->fetchContents($url);
            $articleDom = HTMLDocument::createFromString($articleHtml, LIBXML_NOERROR);

            $this->fixRelativeUrls($articleDom, $url);

            $contentNode = $articleDom->querySelector('.c-blogs-post__body');
            if ($contentNode !== null) {
                $contentHtml .= $this->getInnerHtml($contentNode, $articleDom);
            }
        } catch (\HttpException) {
            $contentHtml .= '<p>Failed to load article content.</p>';
        }

        return [
            'uri' => $url,
            'title' => $title,
            'author' => $author,
            'timestamp' => $timestamp,
            'content' => $contentHtml,
        ];
    }

    private function fixRelativeUrls(HTMLDocument $dom, string $baseUrl): void
    {
        $elements = $dom->querySelectorAll('img, a, video, source, iframe');
        foreach ($elements as $element) {
            $src = $element->getAttribute('src');
            if ($src !== null && $src !== '') {
                $element->setAttribute('src', $this->resolveUrl($baseUrl, $src));
            }

            $href = $element->getAttribute('href');
            if ($href !== null && $href !== '') {
                $element->setAttribute('href', $this->resolveUrl($baseUrl, $href));
            }

            $poster = $element->getAttribute('poster');
            if ($poster !== null && $poster !== '') {
                $element->setAttribute('poster', $this->resolveUrl($baseUrl, $poster));
            }

            if ($element->localName === 'img') {
                // Preserve the no-referrer intent without leaking a <meta> tag.
                $element->setAttribute('referrerpolicy', 'no-referrer');

                $dataSrc = $element->getAttribute('data-src');
                if ($dataSrc !== null && $dataSrc !== '') {
                    $currentSrc = $element->getAttribute('src');
                    if ($currentSrc === null || $currentSrc === '' || str_starts_with($currentSrc, 'data:') === true) {
                        $element->setAttribute('src', $this->resolveUrl($baseUrl, $dataSrc));
                    }
                }

                if ($this->shouldEmbedImages() === true) {
                    $finalSrc = $element->getAttribute('src') ?? '';
                    if ($finalSrc !== '' && str_starts_with($finalSrc, 'data:') === false) {
                        $element->setAttribute('src', $this->embedImage($finalSrc));
                    }
                }
            }
        }
    }

    private function getInnerHtml(Element $node, HTMLDocument $dom): string
    {
        $innerHTML = '';
        foreach ($node->childNodes as $child) {
            $innerHTML .= $dom->saveHtml($child);
        }
        return $innerHTML;
    }

    private function resolveUrl(string $baseUrl, string $url): string
    {
        if (str_starts_with($url, 'http://') === true || str_starts_with($url, 'https://') === true) {
            return $url;
        }
        $parsed = parse_url($baseUrl);
        $scheme = $parsed['scheme'] ?? 'https';
        $host = $parsed['host'] ?? '';
        $path = $parsed['path'] ?? '/';

        if (str_starts_with($url, '/') === true) {
            return $scheme . '://' . $host . $url;
        }

        $basePath = dirname($path);
        if ($basePath === '.') {
            $basePath = '/';
        }
        if (str_ends_with($basePath, '/') === false) {
            $basePath .= '/';
        }
        return $scheme . '://' . $host . $basePath . $url;
    }
}
