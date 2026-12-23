<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function extract_css_background_image;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function strip_invisible_unicode;
use function urljoin;

final class ActivisionResearchBridge extends BridgeAbstract
{
    public const NAME = 'Activision Research Blog';
    public const URI = 'https://research.activision.com';
    public const DESCRIPTION = 'Posts from the Activision Research blog';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 86400;

    private const int DEFAULT_LIMIT = 10;
    private const int MAX_LIMIT = 50;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';
    private const string IMAGE_STYLE = 'max-width:100%;height:auto';

    public const PARAMETERS = ['' => [
        'limit' => [
            'name' => 'Limit',
            'type' => 'number',
            'defaultValue' => self::DEFAULT_LIMIT,
            'title' => 'Number of articles to fetch (max 50)',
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
            'title' => 'Download article images server-side and embed them as data URIs. Auto enables this whenever a proxy profile is selected',
        ],
    ]];

    public function collectData(): void
    {
        $limit = clamp((int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT), 1, self::MAX_LIMIT);

        $dom = $this->fetchDom(self::URI);
        $container = $dom->querySelector('div[id="home-blog-feed"]');
        if ($container === null) {
            throwServerException(sprintf('Unable to find the blog feed on `%s`', self::URI));
        }

        $count = 0;
        foreach ($container->querySelectorAll('div.blog-entry') as $article) {
            if ($count >= $limit) {
                break;
            }

            $link = $article->querySelector('a');
            $href = trim($link?->getAttribute('href') ?? '');
            if ($href === '') {
                continue;
            }
            $href = urljoin(self::URI, $href);

            $titleDiv = $article->querySelector('div.title');
            $title = strip_invisible_unicode(trim($titleDiv->textContent ?? ''));
            if ($title === '') {
                continue;
            }

            $authorDiv = $article->querySelector('div.author');
            $author = strip_invisible_unicode(trim($authorDiv->textContent ?? ''));

            $dateDiv = $article->querySelector('div.pubdate');
            $timestamp = null;
            $date = trim($dateDiv->textContent ?? '');
            if ($date !== '') {
                $parsed = strtotime($date);
                if ($parsed !== false) {
                    $timestamp = $parsed;
                }
            }

            $blogImg = '';
            $blogImgDiv = $article->querySelector('div.blog-img');
            if ($blogImgDiv !== null) {
                $img = extract_css_background_image($blogImgDiv->getAttribute('style') ?? '');
                if ($img !== null && $img !== '') {
                    $blogImg = urljoin(self::URI, $img);
                }
            }

            $entryHtml = $this->fetchHtml($href);
            if ($entryHtml === '') {
                continue;
            }
            $entryDom = parseHtmlDocument($entryHtml);
            $contentElement = $entryDom->querySelector('div.blog-body');
            if ($contentElement === null) {
                continue;
            }

            foreach (['script', 'iframe', 'input', 'form'] as $tag) {
                foreach ($contentElement->querySelectorAll($tag) as $el) {
                    $el->remove();
                }
            }
            foreach ($contentElement->querySelectorAll('.cmp-text > p > b') as $bold) {
                $bold->remove();
            }

            $this->resolveUrls($contentElement, $href);
            $this->embedImages($contentElement);

            $content = '';
            if ($blogImg !== '') {
                $content .= sprintf('<img src="%s" alt="" style="%s">', e($this->maybeEmbedImage($blogImg)), self::IMAGE_STYLE);
            }
            $content .= break_annoying_html_tags($contentElement->innerHTML);

            $item = [
                'title' => $title,
                'author' => $author,
                'uri' => $href,
                'content' => $content,
                'uid' => $href,
            ];
            if ($timestamp !== null) {
                $item['timestamp'] = $timestamp;
            }

            $this->items[] = $item;
            $count++;
        }

        if ($this->items === []) {
            throwServerException('No blog posts found. The page layout may have changed.');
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

    private function maybeEmbedImage(string $url): string
    {
        if ($url !== '' && $this->shouldEmbedImages() === true) {
            return $this->embedImage($url);
        }

        return $url;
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

    private function fetchDom(string $url): \Dom\HTMLDocument
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getSimpleHTMLDOM($url);
        }

        return getProtectedSimpleHTMLDOM($url, $profile, [
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => self::CACHE_TIMEOUT,
        ]);
    }

    private function fetchHtml(string $url): string
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getContents($url);
        }

        return getProtectedContents($url, $profile, [
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => self::CACHE_TIMEOUT,
        ]);
    }

    private function resolveUrls(\Dom\Element $root, string $base): void
    {
        foreach ($root->querySelectorAll('[src],[href]') as $el) {
            foreach (['src', 'href'] as $attr) {
                $value = $el->getAttribute($attr);
                if ($value === null || $value === '' || str_starts_with($value, 'data:') === true) {
                    continue;
                }
                $el->setAttribute($attr, urljoin($base, $value));
            }
        }
    }

    private function embedImages(\Dom\Element $root): void
    {
        foreach ($root->querySelectorAll('img[src]') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src === '' || str_starts_with($src, 'data:') === true) {
                continue;
            }
            $img->setAttribute('src', $this->maybeEmbedImage($src));
            $img->removeAttribute('srcset');
            $img->removeAttribute('sizes');
        }
    }
}
