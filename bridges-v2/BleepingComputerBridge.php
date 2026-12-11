<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\FeedExpander;

final class BleepingComputerBridge extends FeedExpander
{
    public const NAME = 'Bleeping Computer';
    public const URI = 'https://www.bleepingcomputer.com/';
    public const DESCRIPTION = 'Returns the newest articles.';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        '' => [
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'defaultValue' => 'direct',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                ],
                'title' => 'Server-side profile used for article requests. Configure PROXY_PROFILE_CF_PROXY_URL first',
            ],
        ],
    ];

    private const int ARTICLE_CACHE_TTL = 86400;
    private const int PROXY_TIMEOUT_MS = 120000;

    private const array SPONSOR_DOMAINS = [
        'wiz.io',
        'threatlocker.com',
        'adaptivesecurity.com',
        'kaseya.com',
    ];

    private const array AD_SELECTORS = [
        'div[class*="cz-related-article-wrapp"]',
        '.cz-post-comment-wrapp',
        '.cz-news-like-wrapp',
        '.article-callout',
        '.addthis_toolbox',
        '.addthis_default_style',
        '.addthis_32x32_style',
        '.addthis_button_twitter',
        '.addthis_button_linkedin',
        '.addthis_button_facebook',
        '.twitter',
        '.bc_social_icons',
        '.bc_goto_top',
        '[title="Back to Top"]',
        '.spon_res',
        '[data-freestar-ad]',
        'ins.adsbygoogle',
        '#wibble',
        'a[href^="https://www.wiz.io/"]',
        'a[href^="https://www.threatlocker.com/"]',
        'a[href^="https://www.adaptivesecurity.com/"]',
        'a[href^="https://www.kaseya.com/lp/"]',
        '.fl_ad',
    ];

    public function collectData(): void
    {
        $this->collectExpandableDatas(self::URI . 'feed/');
    }

    protected function parseItem(array $item): array
    {
        $uri = $item['uri'] ?? null;
        if (is_string($uri) === false || $uri === '') {
            return $item;
        }

        try {
            $html = $this->fetchArticle($uri);
        } catch (\Throwable $e) {
            $this->logger?->warning('bleepingcomputer: failed to fetch article ' . $uri . ': ' . $e->getMessage());
            return $item;
        }

        if ($html === '') {
            return $item;
        }

        $articleBody = parseHtmlDocument($html)->querySelector('div.articleBody');
        if ($articleBody === null) {
            $this->logger?->warning('bleepingcomputer: article body not found at ' . $uri);
            return $item;
        }

        $this->removeJunk($articleBody);
        $this->unwrapFigureDivs($articleBody);
        $this->unwrapAdDivs($articleBody);
        $this->removeEmptyDivs($articleBody);
        $this->normalizeMedia($articleBody);

        $content = trim($articleBody->outerHTML);
        if ($content !== '') {
            $item['content'] = $content;
        }

        return $item;
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['cf'], true) === true ? $profile : 'direct';
    }

    private function fetchArticle(string $uri): string
    {
        $profile = $this->getProfile();
        if ($profile === 'direct') {
            return getContents($uri);
        }

        return getProtectedContents($uri, $profile, [
            'cache_ttl' => self::ARTICLE_CACHE_TTL,
            'timeout' => self::PROXY_TIMEOUT_MS,
        ]);
    }

    private function removeJunk(\Dom\Element $articleBody): void
    {
        foreach (['style', 'script', 'noscript'] as $selector) {
            foreach ($articleBody->querySelectorAll($selector) as $junk) {
                $junk->remove();
            }
        }

        foreach (self::AD_SELECTORS as $selector) {
            foreach ($articleBody->querySelectorAll($selector) as $junk) {
                $junk->remove();
            }
        }

        foreach ($articleBody->querySelectorAll('.bc-heading') as $heading) {
            $text = strtolower($heading->textContent ?? '');
            if (str_contains($text, 'sponsor posts') === false) {
                continue;
            }
            $next = $heading->nextElementSibling;
            if ($next !== null && $next->localName === 'ul') {
                $next->remove();
            }
            $heading->remove();
        }
    }

    private function unwrapFigureDivs(\Dom\Element $articleBody): void
    {
        foreach (iterator_to_array($articleBody->childNodes) as $child) {
            if ($child instanceof \Dom\Element === false || $child->localName !== 'div') {
                continue;
            }

            $figures = $child->querySelectorAll('figure');
            if ($figures->length === 0) {
                continue;
            }

            foreach ($figures as $figure) {
                $child->before($figure);
            }

            $child->remove();
        }
    }

    private function unwrapAdDivs(\Dom\Element $articleBody): void
    {
        foreach (iterator_to_array($articleBody->childNodes) as $child) {
            if ($child instanceof \Dom\Element === false || $child->localName !== 'div') {
                continue;
            }

            $hasSponsorLink = false;
            foreach (self::SPONSOR_DOMAINS as $domain) {
                if ($child->querySelector('a[href*="' . $domain . '"]') !== null) {
                    $hasSponsorLink = true;
                    break;
                }
            }

            $style = $child->getAttribute('style') ?? '';
            $hasClass = ($child->getAttribute('class') ?? '') !== '';
            $hasBlankTargetLink = $child->querySelector('a[target="_blank"]') !== null;
            $isAdWidthBox = str_starts_with($style, 'width:') === true && $hasClass === false && $hasBlankTargetLink === true;

            if ($hasSponsorLink === false && $isAdWidthBox === false) {
                continue;
            }

            foreach ($child->querySelectorAll('img') as $img) {
                $child->before($img);
            }

            $child->remove();
        }
    }

    private function removeEmptyDivs(\Dom\Element $articleBody): void
    {
        foreach ($articleBody->querySelectorAll('div') as $div) {
            $text = trim($div->textContent ?? '');
            if ($text === '' && $div->querySelector('img, figure, video, iframe') === null) {
                $div->remove();
            }
        }
    }

    private function normalizeMedia(\Dom\Element $articleBody): void
    {
        foreach ($articleBody->querySelectorAll('picture') as $picture) {
            $img = $picture->querySelector('img');
            if ($img !== null) {
                $picture->before($img);
            }
            $picture->remove();
        }

        foreach ($articleBody->querySelectorAll('img') as $img) {
            $this->restoreLazyImage($img);

            foreach (['srcset', 'sizes', 'loading', 'onload', 'data-src', 'data-srcset', 'data-original', 'data-lazy-src', 'data-cfsrc', 'data-src-retina'] as $attr) {
                if ($img->hasAttribute($attr) === true) {
                    $img->removeAttribute($attr);
                }
            }

            $img->setAttribute('style', 'max-width:100%;height:auto;');
        }
    }

    private function restoreLazyImage(\Dom\Element $img): void
    {
        $src = $img->getAttribute('src') ?? '';
        if ($src !== '' && str_starts_with($src, 'data:') === false) {
            return;
        }

        foreach (['data-src', 'data-original', 'data-lazy-src', 'data-cfsrc'] as $attr) {
            $candidate = $img->getAttribute($attr);
            if ($candidate !== null && $candidate !== '' && str_starts_with($candidate, 'data:') === false) {
                $img->setAttribute('src', $candidate);
                return;
            }
        }

        foreach (['data-srcset', 'srcset'] as $attr) {
            $candidate = $img->getAttribute($attr);
            if ($candidate === null || $candidate === '') {
                continue;
            }
            $url = self::bestSrcsetUrl($candidate);
            if ($url !== null) {
                $img->setAttribute('src', $url);
                return;
            }
        }

        if ($src === '' || str_starts_with($src, 'data:') === true) {
            $img->remove();
        }
    }

    private static function bestSrcsetUrl(string $srcset): ?string
    {
        $best = null;
        $bestWidth = -1;

        foreach (explode(',', $srcset) as $candidate) {
            $parts = preg_split('/\s+/', trim($candidate));
            if ($parts === false || $parts === [] || $parts[0] === '') {
                continue;
            }

            $url = $parts[0];
            if (str_starts_with($url, 'data:') === true) {
                continue;
            }

            $width = -1;
            if (isset($parts[1]) === true && preg_match('/^(\d+)w$/', $parts[1], $m) === 1) {
                $width = (int) $m[1];
            }

            if ($width >= $bestWidth) {
                $bestWidth = $width;
                $best = $url;
            }
        }

        return $best;
    }
}
