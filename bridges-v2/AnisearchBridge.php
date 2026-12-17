<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class AnisearchBridge extends BridgeAbstract
{
    public const NAME = 'Anisearch';
    public const URI = 'https://www.anisearch.de';
    public const DESCRIPTION = 'Feed for Anisearch';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 1800;

    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    public const PARAMETERS = [
        [
            'language' => [
                'name' => 'Site Language',
                'type' => 'list',
                'values' => [
                    'Japanese' => 'jp',
                    'English' => 'com',
                    'German' => 'de',
                    'Spanish' => 'es',
                    'French' => 'fr',
                    'Italian' => 'it',
                ],
                'defaultValue' => 'com',
            ],
            'dubbed' => [
                'name' => 'Dubbed Language',
                'type' => 'list',
                'values' => [
                    'Japanese' => 'jp',
                    'English' => 'com',
                    'German' => 'de',
                    'Spanish' => 'es',
                    'French' => 'fr',
                    'Italian' => 'it',
                ],
                'defaultValue' => 'com',
            ],
            'trailers' => [
                'name' => 'Include Trailers',
                'type' => 'checkbox',
                'title' => 'Will include trailers',
                'defaultValue' => false,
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
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to anisearch media. Auto enables this whenever a proxy profile is selected',
            ],
        ]
    ];

    public function getURI(): string
    {
        $siteLang = (string) $this->getInput('language');
        if ($siteLang === '') {
            $siteLang = 'de';
        }
        return 'https://www.anisearch.' . $siteLang;
    }

    public function collectData(): void
    {
        $siteLang = (string) $this->getInput('language');
        if ($siteLang === '') {
            $siteLang = 'de';
        }

        $dubLang = (string) $this->getInput('dubbed');
        if ($dubLang === '') {
            $dubLang = 'de';
        }

        $includeTrailers = (bool) $this->getInput('trailers');
        $limit = $includeTrailers === true ? 5 : 10;

        $baseUrl = 'https://www.anisearch.' . $siteLang;
        $categoryUrl = $baseUrl . '/anime/index/page-1?char=all&dubbed=' . $dubLang . '&sort=newest&order=desc&view=4';

        $html = $this->fetchContents($categoryUrl);
        $dom = parseHtmlDocument($html);

        $listItems = $dom->querySelectorAll('li.btype0');
        $count = 0;

        foreach ($listItems as $li) {
            if ($li instanceof \Dom\Element === false) {
                continue;
            }
            if ($count >= $limit) {
                break;
            }

            $a = $li->querySelector('a');
            if ($a instanceof \Dom\Element === false) {
                continue;
            }

            $titleSpan = $a->querySelector('span.title');
            $title = $titleSpan instanceof \Dom\Element ? ($titleSpan->textContent ?? 'Unknown Title') : 'Unknown Title';

            $href = $a->getAttribute('href');
            if (is_string($href) === false || $href === '') {
                continue;
            }
            $url = urljoin($baseUrl, $href);

            $articleHtml = $this->fetchContents($url);
            $articleDom = parseHtmlDocument($articleHtml);

            $contentDiv = $articleDom->querySelector('div.details-text');
            $headerImage = $articleDom->querySelector('img#details-cover');

            if ($contentDiv instanceof \Dom\Element === false) {
                continue;
            }

            $hiddenElements = $contentDiv->querySelectorAll('.hidden');
            foreach ($hiddenElements as $hidden) {
                if ($hidden instanceof \Dom\Element === true) {
                    $hidden->remove();
                }
            }

            if ($this->shouldEmbedImages() === true) {
                foreach ($contentDiv->querySelectorAll('img[src]') as $img) {
                    $imgSrc = $img->getAttribute('src') ?? '';
                    if ($imgSrc !== '' && str_starts_with($imgSrc, 'data:') === false) {
                        $img->setAttribute('src', $this->embedImage(urljoin($baseUrl, $imgSrc)));
                    }
                }
            }

            $contentHtml = $contentDiv->innerHTML ?? '';

            $imageHtml = '';
            if ($headerImage instanceof \Dom\Element === true) {
                $src = $headerImage->getAttribute('src');
                if (is_string($src) === true && $src !== '') {
                    $absoluteSrc = urljoin($baseUrl, $src);
                    if ($this->shouldEmbedImages() === true) {
                        $absoluteSrc = $this->embedImage($absoluteSrc);
                    }
                    $imageHtml = sprintf(
                        '<img src="%s" style="display: block; max-width: 1200px; width: 100%%; height: auto; margin: 1em 0;">',
                        e($absoluteSrc)
                    );
                }
            }

            $ytlink = '';
            if ($includeTrailers === true) {
                $trailerSelector = 'section#trailers > div > div.swiper > ul.swiper-wrapper > li.swiper-slide > a';
                $trailerLink = $articleDom->querySelector($trailerSelector);

                if ($trailerLink instanceof \Dom\Element === true) {
                    $trailerHref = $trailerLink->getAttribute('href');

                    if (is_string($trailerHref) === true && $trailerHref !== '') {
                        $trailerUrl = urljoin($baseUrl, $trailerHref);
                        $trailerHtml = $this->fetchContents($trailerUrl);
                        $trailerDom = parseHtmlDocument($trailerHtml);

                        $iframe = $trailerDom->querySelector('div#video > iframe');

                        if ($iframe instanceof \Dom\Element === true) {
                            $xsrc = $iframe->getAttribute('data-xsrc');

                            if (is_string($xsrc) === true && $xsrc !== '') {
                                $attrs = 'width="560" height="315" frameborder="0" ';
                                $attrs .= 'allow="accelerometer; autoplay; clipboard-write; ';
                                $attrs .= 'encrypted-media; gyroscope; picture-in-picture; web-share" ';
                                $attrs .= 'referrerpolicy="strict-origin" allowfullscreen';

                                $ytlink = sprintf(
                                    '<br><iframe src="%s" title="YouTube video player" %s></iframe>',
                                    e($xsrc),
                                    $attrs
                                );
                            }
                        }
                    }
                }
            }

            $this->items[] = [
                'title' => trim($title),
                'uri' => $url,
                'content' => $imageHtml . '<br>' . $contentHtml . $ytlink,
            ];

            $count++;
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
}
