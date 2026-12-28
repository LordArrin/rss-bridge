<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function read_json_path;
use function urljoin;

final class NatureResearchBridge extends BridgeAbstract
{
    public const NAME = 'Nature Research';
    public const URI = 'https://www.nature.com';
    public const DESCRIPTION = 'Latest research articles from Nature Portfolio journals';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const int MAX_ITEMS = 20;
    private const int ARTICLE_CACHE_TTL = 86400;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    private const array JOURNALS = [
        'Nature' => 'nature',
        'Nature Biotechnology' => 'nbt',
        'Nature Neuroscience' => 'neuro',
        'Nature Genetics' => 'ng',
        'Nature Immunology' => 'ni',
        'Nature Methods' => 'nmeth',
        'Nature Chemistry' => 'nchem',
        'Nature Materials' => 'nmat',
        'Nature Machine Intelligence' => 'natmachintell',
    ];

    private const array JUNK = [
        'section[data-recommended=jobs]',
        'span[data-recommended=jobs]',
        '#further-reading-section',
        'figure div.u-text-right.u-hide-print',
    ];

    private const array PAYWALL = [
        'div.c-article-access-provider',
        'h2#access-options',
        'div[data-component=entitlement-box]',
        'div[class^=LiveAreaSection-]',
        'nav.c-access-options',
    ];

    private const array TEASERS = [
        '.c-article-teaser-text',
        'div.u-clear-both.c-article-wide-figure',
        '.article__teaser',
        '.c-article-references__container',
    ];

    private const array CSS = [
        'wrapper' => 'font-size:14px; line-height:1.6; word-wrap:break-word;',
        'img' => 'display:block; max-width:100%; height:auto; margin:12px 0;',
        'meta' => 'margin:8px 0; font-size:13px; color:#555;',
    ];

    public const PARAMETERS = [
        '' => [
            'journal' => [
                'name' => 'Journal',
                'type' => 'list',
                'values' => self::JOURNALS,
                'defaultValue' => 'nature',
            ],
        ],
        'global' => [
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                    'FlareSolverr' => 'flaresolverr',
                    'Trawl' => 'trawl',
                ],
                'defaultValue' => self::DEFAULT_PROXY_PROFILE,
                'title' => 'nature.com may answer 503 to datacenter IPs; a browser profile helps',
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
            ],
        ],
    ];

    private function journal(): string
    {
        $journal = (string) $this->getInput('journal');

        return in_array($journal, self::JOURNALS, true) === true ? $journal : 'nature';
    }

    public function getURI(): string
    {
        return self::URI . '/' . $this->journal() . '/research-articles';
    }

    public function getName(): string
    {
        $label = array_search($this->journal(), self::JOURNALS, true);

        return self::NAME . ' - ' . (is_string($label) === true ? $label : 'Nature');
    }

    public function collectData(): void
    {
        $dom = $this->fetchDom($this->getURI());

        foreach ($dom->querySelectorAll('.app-article-list-row__item') as $row) {
            if (count($this->items) >= self::MAX_ITEMS) {
                break;
            }

            $link = $row->querySelector('a');
            if ($link === null) {
                continue;
            }

            $href = trim($link->getAttribute('href') ?? '');
            $title = trim($link->textContent ?? '');
            if ($href === '' || $title === '') {
                continue;
            }

            $uri = urljoin(self::URI, $href);
            $datetime = $row->querySelector('.c-meta time')?->getAttribute('datetime') ?? '';
            $listed = $datetime !== '' ? strtotime($datetime) : false;

            $article = $this->article($uri);
            $timestamp = $article['timestamp'] > 0 ? $article['timestamp'] : ($listed !== false ? $listed : 0);

            $content = $article['content'];
            if ($article['doi'] !== '') {
                $content .= '<p style="' . self::CSS['meta'] . '">DOI: <a href="' . e('https://doi.org/' . $article['doi']) . '">' . e($article['doi']) . '</a></p>';
            }

            $item = [
                'uri' => $uri,
                'uid' => $article['doi'] !== '' ? $article['doi'] : $uri,
                'title' => $title,
                'timestamp' => $timestamp,
                'content' => '<div style="' . self::CSS['wrapper'] . '">' . $content . '</div>',
            ];

            if ($article['author'] !== '') {
                $item['author'] = $article['author'];
            }
            if ($article['categories'] !== []) {
                $item['categories'] = $article['categories'];
            }

            $this->items[] = $item;
        }

        if ($this->items === []) {
            throwServerException('No articles found. The journal layout may have changed or the request was blocked.');
        }
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['cf', 'flaresolverr', 'trawl'], true) === true ? $profile : self::DEFAULT_PROXY_PROFILE;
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
     * @return array{content: string, author: string, doi: string, categories: list<string>, timestamp: int}
     */
    private function article(string $uri): array
    {
        $cacheKey = 'article_' . md5($uri . ($this->shouldEmbedImages() === true ? '|embed' : '|plain'));
        $cached = $this->loadCacheValue($cacheKey);
        if (is_array($cached) === true) {
            $content = $cached['content'] ?? null;
            $author = $cached['author'] ?? null;
            $doi = $cached['doi'] ?? null;
            $categories = $cached['categories'] ?? null;
            $timestamp = $cached['timestamp'] ?? null;
            if (is_string($content) === true && is_string($author) === true && is_string($doi) === true && is_array($categories) === true && is_int($timestamp) === true) {
                return [
                    'content' => $content,
                    'author' => $author,
                    'doi' => $doi,
                    'categories' => array_values(array_filter($categories, is_string(...))),
                    'timestamp' => $timestamp,
                ];
            }
        }

        $result = ['content' => '', 'author' => '', 'doi' => '', 'categories' => [], 'timestamp' => 0];

        try {
            $dom = $this->fetchDom($uri, self::ARTICLE_CACHE_TTL);
        } catch (\Throwable $e) {
            $this->logger?->info('nature: could not fetch article ' . $uri . ': ' . $e->getMessage());
            return $result;
        }

        $path = parse_url($uri, PHP_URL_PATH);
        if (is_string($path) === true && str_starts_with($path, '/immersive/') === true) {
            $result['author'] = $this->immersiveAuthors($dom);
            $published = $dom->querySelector('time[itemprop="datePublished"]')?->getAttribute('datetime') ?? '';
            if ($published === '') {
                $published = $dom->querySelector('meta[property="article:published"]')?->getAttribute('content') ?? '';
            }
            $result['timestamp'] = $this->parseDate($published);

            $main = $dom->querySelector('main');
            if ($main !== null) {
                foreach ($main->querySelectorAll('header, nav, button, input, style') as $junk) {
                    $junk->remove();
                }
                $result['content'] = $this->normalize($main->innerHTML, $uri);
            }

            if ($result['content'] !== '') {
                $this->saveCacheValue($cacheKey, $result, self::ARTICLE_CACHE_TTL);
            }

            return $result;
        }

        $entity = null;
        foreach ($dom->querySelectorAll('script[type="application/ld+json"]') as $script) {
            try {
                $decoded = Json::decode($script->textContent ?? '');
            } catch (\JsonException) {
                continue;
            }

            $candidate = is_array($decoded) === true ? read_json_path($decoded, 'mainEntity') : null;
            if (is_array($candidate) === true) {
                $entity = $candidate;
                break;
            }
        }

        $free = false;
        if ($entity !== null) {
            $free = ($entity['isAccessibleForFree'] ?? false) === true;

            $sameAs = $entity['sameAs'] ?? null;
            if (is_string($sameAs) === true && str_starts_with($sameAs, 'https://doi.org/') === true) {
                $result['doi'] = substr($sameAs, strlen('https://doi.org/'));
            }

            $result['author'] = $this->authors($entity['author'] ?? null);
            $result['categories'] = $this->keywords($entity['keywords'] ?? null);
            $published = $entity['datePublished'] ?? null;
            $result['timestamp'] = $this->parseDate(is_string($published) === true ? $published : '');
        }

        foreach ($dom->querySelectorAll(implode(', ', self::JUNK)) as $junk) {
            $junk->remove();
        }
        if ($free === false) {
            foreach ($dom->querySelectorAll(implode(', ', self::PAYWALL)) as $junk) {
                $junk->remove();
            }
        }

        $html = '';
        $body = $dom->querySelector('.c-article-body');
        if ($body !== null) {
            $html = $body->innerHTML;
        } elseif ($free === false) {
            foreach (self::TEASERS as $selector) {
                $node = $dom->querySelector($selector);
                if ($node !== null) {
                    $html .= $node->innerHTML;
                }
            }
        }

        $pdf = $dom->querySelector('div.c-pdf-download a')?->getAttribute('href') ?? '';
        if ($pdf !== '') {
            $html .= '<p><a href="' . e(urljoin($uri, $pdf)) . '">Download PDF</a></p>';
        }

        $result['content'] = $this->normalize($html, $uri);

        if ($result['content'] !== '') {
            $this->saveCacheValue($cacheKey, $result, self::ARTICLE_CACHE_TTL);
        }

        return $result;
    }

    private function immersiveAuthors(\Dom\HTMLDocument $dom): string
    {
        $names = [];
        foreach ($dom->querySelectorAll('.b-credits p') as $node) {
            $name = trim($node->textContent ?? '');
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return implode(', ', $names);
    }

    private function authors(mixed $authors): string
    {
        if (is_array($authors) === false) {
            return '';
        }

        $names = [];
        foreach ($authors as $author) {
            $name = is_array($author) === true ? read_json_path($author, 'name') : null;
            if (is_string($name) === true && trim($name) !== '') {
                $names[] = str_replace(', ', ' ', trim($name));
            }
        }

        return implode(', ', $names);
    }

    /**
     * @return list<string>
     */
    private function keywords(mixed $keywords): array
    {
        if (is_string($keywords) === true) {
            $keywords = explode(',', $keywords);
        }
        if (is_array($keywords) === false) {
            return [];
        }

        $result = [];
        foreach ($keywords as $keyword) {
            if (is_string($keyword) === true && trim($keyword) !== '') {
                $result[] = trim($keyword);
            }
        }

        return $result;
    }

    private function parseDate(string $value): int
    {
        if ($value === '') {
            return 0;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $value .= 'T00:00:00Z';
        }

        $parsed = strtotime($value);

        return $parsed !== false ? $parsed : 0;
    }

    private function normalize(string $html, string $base): string
    {
        if (trim($html) === '') {
            return '';
        }

        $body = parseHtmlFragment($html)?->querySelector('body');
        if ($body === null) {
            return $html;
        }

        foreach ($body->querySelectorAll('a[href]') as $anchor) {
            $href = trim($anchor->getAttribute('href') ?? '');
            if ($href !== '') {
                $anchor->setAttribute('href', urljoin($base, $href));
            }
        }

        $embed = $this->shouldEmbedImages();
        foreach ($body->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src !== '' && str_starts_with($src, 'data:') === false) {
                $absolute = urljoin($base, $src);
                $img->setAttribute('src', $embed === true ? $this->embedImage($absolute) : $absolute);
            }

            $img->setAttribute('style', self::CSS['img']);
            foreach (['width', 'height', 'srcset', 'sizes'] as $attribute) {
                $img->removeAttribute($attribute);
            }
        }

        return break_annoying_html_tags($body->innerHTML, true);
    }
}
