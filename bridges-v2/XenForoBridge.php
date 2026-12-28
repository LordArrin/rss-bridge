<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

final class XenForoBridge extends BridgeAbstract
{
    public const NAME = 'XenForo';
    public const URI = 'https://xenforo.com/';
    public const DESCRIPTION = 'Generates feeds for threads in forums powered by XenForo';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 7200;

    private const string CONTEXT_THREAD = 'Thread';
    private const string VERSION_1 = '1.0';
    private const string VERSION_2 = '2.0';
    private const int DEFAULT_LIMIT = 10;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int ARTICLE_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';
    private const string IMAGE_STYLE = 'max-width:100%; height:auto; display:block; margin:8px 0';
    private const string QUOTE_STYLE = 'color:#495566; background-color:rgb(248,251,253); border:1px solid rgb(111,140,180); font-style:italic;';

    public const PARAMETERS = [
        self::CONTEXT_THREAD => [
            'url' => [
                'name' => 'Thread URL',
                'type' => 'text',
                'required' => true,
                'title' => 'Insert URL to the thread for which the feed should be generated',
                'exampleValue' => 'https://forums.spacebattles.com/threads/spacebattles-trending-stories-and-quests-updated-weekly.1140820/',
            ],
        ],
        'global' => [
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
                'title' => 'Maximum number of posts to return',
            ],
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'FlareSolverr' => 'flaresolverr',
                    'Trawl' => 'trawl',
                    'Cloudflare WARP' => 'cf',
                ],
                'defaultValue' => self::DEFAULT_PROXY_PROFILE,
                'title' => 'Server-side profile used for every request. Configure PROXY_PROFILE_FLARESOLVERR_URL, PROXY_PROFILE_TRAWL_URL or PROXY_PROFILE_CF_PROXY_URL first',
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
                'title' => 'Download post images and embed them as data URIs. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    private string $title = '';
    private string $threadurl = '';
    private string $version = self::VERSION_2;

    public function getName(): string
    {
        if ($this->queriedContext === self::CONTEXT_THREAD && $this->title !== '') {
            return $this->title . ' - ' . self::NAME;
        }

        return parent::getName();
    }

    public function getURI(): string
    {
        if ($this->queriedContext === self::CONTEXT_THREAD && $this->threadurl !== '') {
            return $this->threadurl;
        }

        return parent::getURI();
    }

    public static function hasThreadId(string $url): bool
    {
        $path = parse_url($url, PHP_URL_PATH);
        $target = is_string($path) === true ? $path : '';
        $query = parse_url($url, PHP_URL_QUERY);
        if (is_string($query) === true) {
            $target .= '?' . $query;
        }

        return preg_match('/.+\.\d+\/?/', $target) === 1;
    }

    public function collectData(): void
    {
        $url = filter_var((string) $this->getInput('url'), FILTER_VALIDATE_URL, FILTER_FLAG_PATH_REQUIRED);
        if ($url === false) {
            throwClientException('The URL you provided is invalid');
        }
        $this->threadurl = $url;

        $scheme = parse_url($this->threadurl, PHP_URL_SCHEME);
        if (is_string($scheme) === false || in_array(strtolower($scheme), ['http', 'https'], true) === false) {
            throwClientException('The URL must specify http or https');
        }

        $path = parse_url($this->threadurl, PHP_URL_PATH);
        if ($path === '/') {
            throwClientException('The URL does not link to a valid thread (root path)');
        }

        if (self::hasThreadId($this->threadurl) === false) {
            throwClientException('The URL does not link to a valid thread (ID missing)');
        }

        if (preg_match('/.+\/(page-\d+.*)$/', $this->threadurl, $matches) === 1) {
            $this->threadurl = str_replace($matches[1], '', $this->threadurl);
        }

        $html = $this->fetchDom($this->threadurl);

        $mainContent = $html->querySelector('div.mainContent');
        if ($mainContent !== null) {
            $this->version = self::VERSION_1;
        } else {
            $mainContent = $html->querySelector('div[class~="p-body"]');
            if ($mainContent === null) {
                throwServerException('This forum is currently not supported');
            }
            $this->version = self::VERSION_2;
        }

        if ($this->version === self::VERSION_1) {
            $titleBar = $mainContent->querySelector('div.titleBar > h1');
            $this->title = $titleBar !== null ? trim($titleBar->textContent ?? '') : '';
            $this->extractThreadPostsV1($html, $this->threadurl);
            $this->extractPagesV1($html);
        } else {
            $titleBar = $mainContent->querySelector('div[class~="p-title"] h1');
            $this->title = $titleBar !== null ? trim($titleBar->textContent ?? '') : '';
            $this->extractThreadPostsV2($html, $this->threadurl);
            $this->extractPagesV2($html);
        }

        usort($this->items, static fn(array $a, array $b): int => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));
        $this->items = array_slice($this->items, 0, $this->limit());
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['flaresolverr', 'trawl', 'cf'], true) === true ? $profile : self::DEFAULT_PROXY_PROFILE;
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

    private function shouldEmbedImages(): bool
    {
        return match ((string) $this->getInput('embed_images')) {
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
            self::ARTICLE_CACHE_TTL,
            media_embed_parse_size(self::EMBED_MAX_SIZE),
            $profile !== self::DEFAULT_PROXY_PROFILE ? $profile : null,
            $this->logger,
            1,
            ['timeout' => self::PROXY_TIMEOUT_MS]
        );
    }

    private function limit(): int
    {
        return clamp((int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT), 1, 100);
    }

    private function extractThreadPostsV1(\Dom\HTMLDocument $html, string $url): void
    {
        $lang = $html->querySelector('html')?->getAttribute('lang') ?? 'en-US';

        foreach ($html->querySelectorAll('#messageList > li') as $post) {
            $id = $post->getAttribute('id');
            if ($id === null || $id === '') {
                continue;
            }

            $content = $post->querySelector('.messageContent > article');
            if ($content === null) {
                continue;
            }

            foreach ($content->querySelectorAll('.bbCodeQuote') as $quote) {
                $quote->setAttribute('style', self::QUOTE_STYLE);
            }
            foreach ($content->querySelectorAll('script') as $script) {
                $script->remove();
            }

            $contentHtml = $this->normalize($content, $url);

            foreach ($content->querySelectorAll('.bbCodeQuote') as $quote) {
                $quote->remove();
            }

            $item = [
            'uri' => $url . '#' . $id,
            'uid' => $id,
            'title' => $this->shortTitle(trim($content->textContent ?? '')),
            'content' => $contentHtml,
            'author' => $post->getAttribute('data-author') ?? '',
            ];

            $abbr = $post->querySelector('abbr.DateTime');
            if ($abbr !== null) {
                $item['timestamp'] = (int) ($abbr->getAttribute('data-time') ?? '0');
            } else {
                $span = $post->querySelector('span.DateTime');
                $item['timestamp'] = $this->fixDate($span?->getAttribute('title') ?? '', $lang);
            }

            $this->items[] = $item;
        }
    }

    private function extractThreadPostsV2(\Dom\HTMLDocument $html, string $url): void
    {
        $lang = $html->querySelector('html')?->getAttribute('lang') ?? 'en-US';

        foreach ($html->querySelectorAll('div[class~="block-body"] article') as $post) {
            $id = $post->getAttribute('id');
            if ($id === null || $id === '') {
                continue;
            }

            $content = $post->querySelector('div[class~="message-content"] article');
            if ($content === null) {
                continue;
            }

            $time = $post->querySelector('time[datetime]');
            if ($time !== null) {
                $timestamp = strtotime($time->getAttribute('datetime') ?? '');
                $timestamp = $timestamp !== false ? $timestamp : 0;
            } else {
                $fallback = $post->querySelector('time');
                $timestamp = $this->fixDate($fallback?->getAttribute('title') ?? '', $lang);
            }

            $this->items[] = [
                'uri' => $url . '#' . $id,
                'uid' => $id,
                'title' => $this->shortTitle(trim($content->textContent ?? '')),
                'content' => $this->normalize($content, $url),
                'author' => $post->getAttribute('data-author') ?? '',
                'timestamp' => $timestamp,
            ];
        }
    }

    private function extractPagesV1(\Dom\HTMLDocument $html): void
    {
        $pageNav = $html->querySelector('div.PageNav');
        if ($pageNav === null) {
            return;
        }

        $lastpage = (int) ($pageNav->getAttribute('data-last') ?? '1');
        $baseurl = $pageNav->getAttribute('data-baseurl') ?? '';
        $sentinel = $pageNav->getAttribute('data-sentinel') ?? '';
        if ($baseurl === '' || $sentinel === '') {
            return;
        }

        $page = $lastpage;

        do {
            $pageurl = str_replace($sentinel, (string) $page, $baseurl);
            $pageHtml = $this->fetchDom($pageurl, $page !== $lastpage ? self::ARTICLE_CACHE_TTL : self::CACHE_TIMEOUT);
            $this->extractThreadPostsV1($pageHtml, $pageurl);
            $page--;
        } while (count($this->items) < $this->limit() && $page >= 1);
    }

    private function extractPagesV2(\Dom\HTMLDocument $html): void
    {
        $pageNav = $html->querySelector('div.pageNav');
        if ($pageNav === null) {
            return;
        }

        $lastLi = $pageNav->querySelector('li:last-of-type');
        $lastpage = $lastLi !== null ? (int) trim($lastLi->textContent ?? '') : 1;
        $lastAnchor = $pageNav->querySelector('li:last-of-type a');
        $baseurl = $lastAnchor?->getAttribute('href') ?? '';
        if ($baseurl === '') {
            return;
        }

        $baseurl = urljoin($this->threadurl, $baseurl);
        $baseurl = strtr($baseurl, ['page-' . $lastpage => 'page-{{sentinel}}']);
        $page = $lastpage;

        do {
            $pageurl = strtr($baseurl, ['{{sentinel}}' => (string) $page]);
            $pageHtml = $this->fetchDom($pageurl, $page !== $lastpage ? self::ARTICLE_CACHE_TTL : self::CACHE_TIMEOUT);
            $this->extractThreadPostsV2($pageHtml, $pageurl);
            $page--;
        } while (count($this->items) < $this->limit() && $page >= 1);
    }

    private function shortTitle(string $title): string
    {
        if (strlen($title) <= 70) {
            return $title;
        }

        $end = strpos($title, ' ', 70);

        return ($end !== false ? substr($title, 0, $end) : substr($title, 0, 70)) . '...';
    }

    private function normalize(\Dom\Element $content, string $base): string
    {
        foreach ($content->querySelectorAll('a[href]') as $anchor) {
            $href = trim($anchor->getAttribute('href') ?? '');
            if ($href !== '') {
                $anchor->setAttribute('href', urljoin($base, $href));
            }
        }

        $embed = $this->shouldEmbedImages();
        foreach ($content->querySelectorAll('img') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src !== '' && str_starts_with($src, 'data:') === false) {
                $absolute = urljoin($base, $src);
                $img->setAttribute('src', $embed === true ? $this->embedImage($absolute) : $absolute);
            }
            $img->setAttribute('style', self::IMAGE_STYLE);
            foreach (['width', 'height', 'srcset', 'sizes'] as $attribute) {
                $img->removeAttribute($attribute);
            }
        }

        return $content->innerHTML;
    }

    private function fixDate(string $date, string $lang = 'en-US'): int
    {
        if ($date === '') {
            return 0;
        }

        $monthsEn = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

        if ($lang === 'de-DE') {
            $monthsDe = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
            $monthsDeShort = ['Jan.', 'Feb.', 'Mär.', 'Apr.', 'Mai', 'Juni', 'Juli', 'Aug.', 'Sep.', 'Okt.', 'Nov.', 'Dez.'];
            $date = str_ireplace($monthsDe, $monthsEn, $date);
            $date = str_ireplace($monthsDeShort, $monthsEn, $date);
            $parsed = \DateTime::createFromFormat('d M Y \u\m H:i \U\h\r', $date);
        } else {
            $parsed = \DateTime::createFromFormat('M d, Y \a\t H:i A', $date);
        }

        return $parsed instanceof \DateTime ? $parsed->getTimestamp() : 0;
    }
}
