<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class DagensNyheterDirektBridge extends BridgeAbstract
{
    public const NAME = 'Dagens Nyheter Direkt';
    public const URI = 'https://www.dn.se/direkt/';
    public const DESCRIPTION = 'Latest news summarised by Dagens Nyheter';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    public const PARAMETERS = [[
        'limit' => [
            'name' => 'Limit',
            'type' => 'number',
            'defaultValue' => 20,
            'title' => 'Number of articles to fetch'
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
            'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to dn.se media. Auto enables this whenever a proxy profile is selected',
        ],
    ]];

    public function getIcon(): string
    {
        return 'https://cdn.dn-static.se/images/favicon__c2dd3284b46ffdf4d520536e526065fa8.svg';
    }

    public function collectData(): void
    {
        $limit = (int)$this->getInput('limit');
        if ($limit <= 0) {
            $limit = 20;
        }

        $baseUrl = parse_url(self::URI, PHP_URL_SCHEME) . '://' . parse_url(self::URI, PHP_URL_HOST);
        $newsUrl = $baseUrl . '/ajax/direkt/';

        $html = $this->fetchContents($newsUrl);
        if ($html === '') {
            throwServerException('Could not fetch: ' . $newsUrl);
        }

        $dom = parseHtmlDocument($html);

        $this->resolveRelativeUrls($dom->documentElement, $baseUrl);

        $articles = $dom->querySelectorAll('article');

        foreach ($articles as $element) {
            if (count($this->items) >= $limit) {
                break;
            }

            $button = $element->querySelector('button');
            if ($button === null) {
                continue;
            }

            $link = $button->getAttribute('data-link') ?? '';
            if ($link === '') {
                continue;
            }

            $datetime = $element->getAttribute('data-publication-time') ?? '';
            $url = $baseUrl . $link;

            $titleEl = $element->querySelector('h2');
            $title = $titleEl !== null ? trim($titleEl->textContent ?? '') : '';
            if ($title === '') {
                continue;
            }

            $authorEl = $element->querySelector('div.ds-byline__titles');
            $author = $authorEl !== null ? trim($authorEl->textContent ?? '') : '';

            $articleContent = $element->querySelector('div.direkt-post__content');
            $articleHtml = '';

            $figure = $element->querySelector('figure');
            if ($figure !== null) {
                $img = $figure->querySelector('img');
                $figcaption = $figure->querySelector('figcaption');

                if ($img !== null) {
                    $src = $this->realImageSrc($img);
                    if ($src !== '') {
                        $src = urljoin($baseUrl, $src);
                        if ($this->shouldEmbedImages() === true) {
                            $src = $this->embedImage($src);
                        }
                        $img->setAttribute('src', $src);
                        $img->removeAttribute('srcset');
                        $img->removeAttribute('sizes');
                    }
                    $articleHtml .= $dom->saveHtml($img);
                }
                if ($figcaption !== null) {
                    $articleHtml .= '<p><i>' . trim($figcaption->textContent ?? '') . '</i></p>';
                }
            }

            if ($articleContent !== null) {
                $paragraphs = $articleContent->querySelectorAll('p');
                foreach ($paragraphs as $p) {
                    $articleHtml .= $dom->saveHtml($p);
                }
            }

            $timestamp = null;
            if ($datetime !== '') {
                $parsed = strtotime($datetime);
                if ($parsed !== false) {
                    $timestamp = $parsed;
                }
            }

            $this->items[] = [
                'uri' => $url,
                'title' => $title,
                'author' => $author,
                'timestamp' => $timestamp,
                'content' => trim($articleHtml),
            ];
        }
    }

    private function realImageSrc(\Dom\Element $img): string
    {
        $dataSrc = trim($img->getAttribute('data-src') ?? '');
        if ($dataSrc !== '' && str_starts_with($dataSrc, 'data:') === false) {
            return $dataSrc;
        }

        $srcset = trim($img->getAttribute('data-srcset') ?? '');
        if ($srcset === '') {
            $srcset = trim($img->getAttribute('srcset') ?? '');
        }
        if ($srcset !== '') {
            $url = $this->srcsetUrl($srcset);
            if ($url !== '') {
                return $url;
            }
        }

        $src = trim($img->getAttribute('src') ?? '');
        if ($src !== '' && str_starts_with($src, 'data:') === false) {
            return $src;
        }

        return '';
    }

    private function srcsetUrl(string $srcset): string
    {
        $best = '';
        $bestWidth = -1;

        foreach (explode(',', $srcset) as $candidate) {
            $parts = preg_split('/\s+/', trim($candidate));
            if ($parts === false || $parts === []) {
                continue;
            }

            $url = $parts[0];
            if ($url === '' || str_starts_with($url, 'data:') === true) {
                continue;
            }

            $width = 0;
            if (isset($parts[1]) === true && str_ends_with($parts[1], 'w') === true) {
                $width = (int) rtrim($parts[1], 'w');
            }

            if ($width >= $bestWidth) {
                $bestWidth = $width;
                $best = $url;
            }
        }

        return $best;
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

    private function resolveRelativeUrls(?\Dom\Element $container, string $baseUrl): void
    {
        if ($container === null) {
            return;
        }

        $base = rtrim($baseUrl, '/');
        $elements = $container->querySelectorAll('[src], [href]');
        foreach ($elements as $el) {
            foreach (['src', 'href'] as $attr) {
                $value = $el->getAttribute($attr);
                if ($value === null) {
                    continue;
                }
                if (str_starts_with($value, '/') === true && str_starts_with($value, '//') === false) {
                    $el->setAttribute($attr, $base . $value);
                }
            }
        }
    }
}
