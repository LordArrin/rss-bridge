<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function break_annoying_html_tags;
use function e;
use function html_find_seo_metadata;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function strip_invisible_unicode;
use function urljoin;

final class GoodreadsBridge extends BridgeAbstract
{
    public const NAME = 'Goodreads';
    public const URI = 'https://www.goodreads.com/';
    public const DESCRIPTION = 'Various RSS feeds from Goodreads';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 1800;

    public const string CONTEXT_AUTHOR_BOOKS = 'Books by Author';

    private const array CSS = [
        'img' => 'display: block; float: none; clear: both; max-width: 400px; width: auto; height: auto; margin: 16px 0; padding: 0;',
    ];

    private const int DESCRIPTION_CACHE_TTL = 604800;
    private const string APCU_KEY_PREFIX = 'GoodreadsBridge_';
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int PROXY_TIMEOUT_MS = 120000;
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    public const PARAMETERS = [
        'Books by Author' => [
            'author_url' => [
                'name' => "Link to author's page on Goodreads",
                'type' => 'text',
                'required' => true,
                'title' => 'Should look somewhat like goodreads.com/author/show/',
                'pattern' => '^(https:\/\/)?(www\.)?goodreads\.com\/author\/show\/\d+\..*$',
                'exampleValue' => 'https://www.goodreads.com/author/show/38550.Brandon_Sanderson',
            ],
            'published_only' => [
                'name' => 'Show published books only',
                'type' => 'checkbox',
                'required' => false,
                'title' => 'If left unchecked, this will return unpublished books as well',
                'defaultValue' => true,
            ],
            'descriptions' => [
                'name' => 'Fetch book descriptions',
                'type' => 'checkbox',
                'required' => false,
                'title' => 'Loads each book page for its blurb (cached for 7 days)',
                'defaultValue' => true,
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
                'title' => 'Download cover images server-side and embed them as data URIs, so readers need no direct access to the cover hosts. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    private bool $fetchDescriptions = true;

    public function collectData(): void
    {
        $context = $this->queriedContext;

        if ($context !== self::CONTEXT_AUTHOR_BOOKS) {
            throwServerException('Invalid context');
        }

        $authorUrl = $this->getInput('author_url') ?? '';
        if (is_string($authorUrl) === false || $authorUrl === '') {
            throwClientException('Author URL is required');
        }

        $this->fetchDescriptions = (bool) $this->getInput('descriptions');

        $this->collectAuthorBooks($authorUrl);
    }

    private function collectAuthorBooks(string $url): void
    {
        $regex = '/goodreads\.com\/author\/show\/(\d+[^\/?#]*)/';

        if (preg_match($regex, $url, $matches) !== 1) {
            throwClientException('Invalid author URL format');
        }

        $authorSlug = $matches[1];
        $authorListUrl = 'https://www.goodreads.com/author/list/' . $authorSlug . '?sort=original_publication_year';

        $html = $this->fetchHtml($authorListUrl);

        if ($html === '') {
            throwServerException('Empty response from Goodreads author page');
        }

        $dom = parseHtmlDocument($html);

        $rows = $dom->querySelectorAll('tr[itemtype="http://schema.org/Book"]');

        $publishedOnly = (bool) $this->getInput('published_only');
        $now = time();

        foreach ($rows as $row) {
            $dateSpan = $row->querySelector('.uitext');
            $dateSpanText = ($dateSpan !== null) ? ($dateSpan->textContent ?? '') : '';
            $date = null;
            $isPublished = false;

            if (preg_match('/published\s+(?:(?:January|February|March|April|May|June|July|August|September|October|November|December)\s+\d+(?:st|nd|rd|th)?\s+)?(\d{4})/', $dateSpanText, $dateMatches) === 1) {
                $date = $dateMatches[1] . '-01-01';
                $timestamp = strtotime($date);
                $isPublished = ($timestamp !== false && $timestamp <= $now);
            } elseif (preg_match('/expected publication:\s*(?:(?:January|February|March|April|May|June|July|August|September|October|November|December)\s+\d+(?:st|nd|rd|th)?,?\s+)?(\d{4})/', $dateSpanText, $dateMatches) === 1) {
                $date = $dateMatches[1] . '-01-01';
                $isPublished = false;
            } elseif (preg_match('/not yet published/', $dateSpanText) === 1) {
                $isPublished = false;
            } elseif ($publishedOnly === false) {
                $date = date('Y-01-01');
                $isPublished = true;
            } else {
                continue;
            }

            if ($publishedOnly === true && $isPublished === false) {
                continue;
            }

            $bookTitleNode = $row->querySelector('.bookTitle');
            if ($bookTitleNode === null) {
                continue;
            }

            $title = trim($bookTitleNode->textContent ?? '');
            $href = $bookTitleNode->getAttribute('href') ?? '';
            if ($href !== '') {
                $href = urljoin(self::URI, $href);
            }

            $authorNameNode = $row->querySelector('.authorName');
            $authorName = ($authorNameNode !== null) ? trim($authorNameNode->textContent ?? '') : '';

            $coverSrc = $this->coverUrl($row);
            if ($coverSrc !== '' && $this->shouldEmbedImages() === true) {
                $coverSrc = $this->embedImage($coverSrc);
            }

            $content = '';
            if ($coverSrc !== '') {
                $content .= '<a href="' . e($href) . '">';
                $content .= '<img src="' . e($coverSrc) . '" style="' . self::CSS['img'] . '" alt="" />';
                $content .= '</a>';
            }

            if ($this->fetchDescriptions === true && $href !== '') {
                $description = $this->bookDescription($href);
                if ($description !== '') {
                    $content .= '<div>' . $description . '</div>';
                }
            }

            $item = [];
            $item['title'] = $title;
            $item['uri'] = $href;
            $item['author'] = $authorName;
            $item['content'] = $content;
            $item['uid'] = $href;

            if ($date !== null) {
                $timestamp = strtotime($date);
                if ($timestamp !== false) {
                    $item['timestamp'] = $timestamp;
                }
            }

            $this->items[] = $item;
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

    private function fetchHtml(string $url, int $cacheTtl = self::CACHE_TIMEOUT): string
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getContents($url);
        }

        return getProtectedContents($url, $profile, [
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => $cacheTtl,
        ]);
    }

    private function coverUrl(\Dom\Element $row): string
    {
        $cover = $row->querySelector('.bookCover');
        if ($cover === null) {
            return '';
        }
        $img = $cover->localName === 'img' ? $cover : $cover->querySelector('img');
        if ($img === null) {
            return '';
        }
        $src = $img->getAttribute('data-src') ?? '';
        if ($src === '') {
            $src = $img->getAttribute('src') ?? '';
        }
        return $this->normalizeImageUrl($src);
    }

    private function normalizeImageUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }
        $normalized = preg_replace('/\._[^\/]+_\.(jpe?g|png|gif|webp)/i', '._SX400_.$1', $url) ?? $url;
        return urljoin(self::URI, $normalized);
    }

    private function bookDescription(string $bookUrl): string
    {
        $cacheKey = self::APCU_KEY_PREFIX . 'desc_' . md5($bookUrl);
        $cached = apcu_fetch($cacheKey, $success);
        if ($success === true && is_string($cached) === true) {
            return $cached;
        }

        $description = '';
        try {
            $dom = parseHtmlDocument($this->fetchHtml($bookUrl, self::DESCRIPTION_CACHE_TTL));
            $description = $this->extractDescription($dom);
        } catch (\Throwable $e) {
            if ($this->logger !== null) {
                $this->logger->warning('Goodreads description fetch failed for ' . $bookUrl . ': ' . $e->getMessage());
            }
        }

        if ($description !== '') {
            apcu_store($cacheKey, $description, self::DESCRIPTION_CACHE_TTL);
        }
        return $description;
    }

    private function extractDescription(\Dom\HTMLDocument $dom): string
    {
        $best = $this->longestNode($dom->querySelectorAll('div[data-testid="description"] .Formatted'));
        if ($best !== null) {
            return $this->cleanDescription($best->innerHTML);
        }

        $best = $this->longestNode($dom->querySelectorAll('#description span'));
        if ($best !== null) {
            return $this->cleanDescription($best->innerHTML);
        }

        $legacy = $dom->querySelector('#description');
        if ($legacy !== null) {
            return $this->cleanDescription($legacy->innerHTML);
        }

        $metadata = html_find_seo_metadata($dom);
        $og = $metadata['content'] ?? '';
        return is_string($og) === true ? $this->cleanDescription(e($og)) : '';
    }

    /**
     * @param \Dom\NodeList<\Dom\Element> $nodes
     */
    private function longestNode(\Dom\NodeList $nodes): ?\Dom\Element
    {
        $best = null;
        $bestLength = 0;
        foreach ($nodes as $node) {
            $length = mb_strlen(trim($node->textContent ?? ''));
            if ($length > $bestLength) {
                $bestLength = $length;
                $best = $node;
            }
        }
        return $best;
    }

    private function cleanDescription(string $html): string
    {
        return trim(strip_invisible_unicode(break_annoying_html_tags($html)));
    }
}
