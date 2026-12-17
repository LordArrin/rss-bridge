<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function e;
use function extractFromDelimiters;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;

final class NationalGeographicBridge extends BridgeAbstract
{
    public const NAME = 'National Geographic';
    public const URI = 'https://www.nationalgeographic.com/';
    public const DESCRIPTION = 'Fetches the latest articles from the National Geographic';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 7200;

    public const CONFIGURATION = [
        'api_context' => ['required' => true],
        'latest_stories_ids' => ['required' => true],
    ];

    public const PARAMETERS = [
        '' => [
            'full' => [
                'name' => 'Full Article',
                'type' => 'checkbox',
                'title' => 'Enable to load full articles',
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
                'title' => 'Download images server-side and embed them as data URIs, so readers need no direct access to nationalgeographic.com media. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    private const string HUB_ENDPOINT = 'https://www.nationalgeographic.com/proxy/hub';
    private const string LATEST_STORIES_PATH = 'pages/topic/latest-stories';
    private const string STATE_START = "window['__natgeo__']=";
    private const string STATE_END = ';</script>';
    private const string ARTICLE_FRAME_ID = 'natgeo-template1-frame-1';
    private const string ARTICLE_MODULE_ID = 'natgeo-template1-frame-1-module-1';
    private const int ARTICLE_CACHE_TTL = 86400;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    private const array CSS = [
        'figure' => 'margin:8px 0; text-align:left;',
        'img' => 'display:block; max-width:100%; height:auto; margin:8px 0;',
        'figcaption' => 'font-size:12px; color:#888; margin:4px 0;',
    ];

    public function getURI(): string
    {
        return self::URI . self::LATEST_STORIES_PATH;
    }

    public function collectData(): void
    {
        $context = trim((string) $this->getOption('api_context'));
        if ($context === '') {
            throwServerException('Configuration option api_context is empty');
        }

        $moduleIds = $this->moduleIds();
        if ($moduleIds === []) {
            throwServerException('Configuration option latest_stories_ids is empty');
        }

        $stories = [];
        foreach ($moduleIds as $moduleId) {
            $stories = array_merge($stories, $this->fetchTiles($moduleId, $context));
        }

        $loadFull = (bool) $this->getInput('full');

        foreach ($stories as $story) {
            $item = $this->buildStoryItem($story, $loadFull);
            if ($item !== null) {
                $this->items[] = $item;
            }
        }

        if ($this->items === []) {
            throwServerException('No stories could be extracted');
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
     * @return list<string>
     */
    private function moduleIds(): array
    {
        $raw = (string) $this->getOption('latest_stories_ids');

        return array_values(array_filter(array_map(trim(...), explode(',', $raw)), static fn(string $id): bool => $id !== ''));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchTiles(string $moduleId, string $context): array
    {
        $url = self::HUB_ENDPOINT
            . '?context=' . rawurlencode($context)
            . '&id=' . rawurlencode($moduleId)
            . '&moduleType=InfiniteFeedModule&_xhr=pageContent';

        $response = $this->fetchContents($url);
        if ($response === '') {
            return [];
        }

        try {
            $data = Json::decode($response);
        } catch (\JsonException $e) {
            $this->logger?->warning('National Geographic hub returned invalid JSON: ' . $e->getMessage());
            return [];
        }

        if (is_array($data) === false || isset($data['tiles']) === false || is_array($data['tiles']) === false) {
            return [];
        }

        $tiles = array_values(array_filter($data['tiles'], is_array(...)));

        /** @var list<array<string, mixed>> $tiles */
        return $tiles;
    }

    /**
     * @param array<string, mixed> $story
     * @return array<string, mixed>|null
     */
    private function buildStoryItem(array $story, bool $loadFull): ?array
    {
        $title = trim(self::stringValue($story['title'] ?? null));
        if ($title === '') {
            return null;
        }

        $uri = '';
        $storyType = '';
        $ctas = $story['ctas'] ?? null;

        if (is_array($ctas) === true) {
            foreach ($ctas as $component) {
                if (is_array($component) === false) {
                    continue;
                }

                $ctaUrl = self::stringValue($component['url'] ?? null);
                if ($ctaUrl !== '') {
                    $uri = $ctaUrl;
                }

                $ctaIcon = self::stringValue($component['icon'] ?? null);
                if ($ctaIcon !== '') {
                    $storyType = $ctaIcon;
                }
            }
        }

        if ($uri === '') {
            return null;
        }

        $description = trim(self::stringValue($story['description'] ?? null));
        $content = $description !== '' ? '<p>' . e($description) . '</p>' : '';

        $imageSrc = $this->extractStoryImage($story);
        if ($imageSrc !== '') {
            if ($this->shouldEmbedImages() === true) {
                $imageSrc = $this->embedImage($imageSrc);
            }
            $content = '<img src="' . e($imageSrc) . '" style="' . self::CSS['img'] . '">' . $content;
        }

        $item = [
            'uri' => $uri,
            'title' => $title,
            'content' => $content,
            'uid' => $uri,
        ];

        $categories = $this->extractStoryCategories($story);
        if ($categories !== []) {
            $item['categories'] = $categories;
        }

        if ($loadFull === true && $storyType !== 'interactive') {
            $articleData = $this->fetchFullArticle($uri);
            if ($articleData !== null) {
                $item['content'] = $content . $articleData['content'];
                if ($articleData['published_date'] !== null) {
                    $item['timestamp'] = $articleData['published_date'];
                }
                if ($articleData['authors'] !== '') {
                    $item['author'] = $articleData['authors'];
                }
            }
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $story
     */
    private function extractStoryImage(array $story): string
    {
        $img = $story['img'] ?? null;
        if (is_array($img) === false) {
            return '';
        }

        $src = trim(self::stringValue($img['src'] ?? null));

        return $src !== '' ? str_replace(' ', '%20', $src) : '';
    }

    /**
     * @param array<string, mixed> $story
     * @return list<string>
     */
    private function extractStoryCategories(array $story): array
    {
        $tags = $story['tags'] ?? null;
        if (is_array($tags) === false) {
            return [];
        }

        $categories = [];
        foreach ($tags as $tag) {
            $name = is_array($tag) === true ? trim(self::stringValue($tag['name'] ?? null)) : trim(self::stringValue($tag));
            if ($name !== '') {
                $categories[] = $name;
            }
        }

        return $categories;
    }

    /**
     * @return array{content: string, published_date: int|null, authors: string}|null
     */
    private function fetchFullArticle(string $uri): ?array
    {
        $cacheKey = 'article_' . md5($uri);
        $cached = $this->loadArticle($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        try {
            $html = $this->fetchContents($uri);
        } catch (\HttpException $e) {
            $this->logger?->warning('National Geographic article fetch failed: ' . $e->getMessage());
            return null;
        }

        if ($html === '') {
            return null;
        }

        $raw = extractFromDelimiters($html, self::STATE_START, self::STATE_END);
        if ($raw === false || $raw === '') {
            return null;
        }

        try {
            $json = Json::decode($raw);
        } catch (\JsonException $e) {
            $this->logger?->warning('National Geographic article state is not valid JSON: ' . $e->getMessage());
            return null;
        }

        if (is_array($json) === false) {
            return null;
        }

        $frames = $this->articleFrames($json);
        if ($frames === null) {
            return null;
        }

        $module = $this->filterArticleData($frames);
        if ($module === null) {
            return null;
        }

        $edgs = $module['edgs'] ?? null;
        if (is_array($edgs) === false || $edgs === []) {
            return null;
        }

        $article = $edgs[0];
        if (is_array($article) === false) {
            return null;
        }

        $publishedDate = self::stringValue($article['pbDt'] ?? null);
        if ($publishedDate === '') {
            $publishedDate = self::stringValue($article['dt'] ?? null);
        }

        $timestamp = null;
        if ($publishedDate !== '') {
            $parsed = strtotime($publishedDate);
            if ($parsed !== false) {
                $timestamp = $parsed;
            }
        }

        $body = $article['bdy'] ?? null;

        $result = [
            'content' => is_array($body) === true ? $this->renderArticleBody($body) : '',
            'published_date' => $timestamp,
            'authors' => $this->extractAuthors($article),
        ];

        if ($result['content'] !== '') {
            $this->saveCacheValue($cacheKey, $result, self::ARTICLE_CACHE_TTL);
        }

        return $result;
    }

    /**
     * @return array{content: string, published_date: int|null, authors: string}|null
     */
    private function loadArticle(string $cacheKey): ?array
    {
        $cached = $this->loadCacheValue($cacheKey);
        if (is_array($cached) === false) {
            return null;
        }

        $content = $cached['content'] ?? null;
        $authors = $cached['authors'] ?? null;
        $published = $cached['published_date'] ?? null;

        if (is_string($content) === false || $content === '' || is_string($authors) === false) {
            return null;
        }

        if ($published !== null && is_int($published) === false) {
            return null;
        }

        return [
            'content' => $content,
            'published_date' => $published,
            'authors' => $authors,
        ];
    }

    /**
     * @param array<string, mixed> $json
     * @return array<mixed>|null
     */
    private function articleFrames(array $json): ?array
    {
        $page = $json['page'] ?? null;
        if (is_array($page) === false) {
            return null;
        }

        $content = $page['content'] ?? null;
        if (is_array($content) === false) {
            return null;
        }

        foreach (['article', 'prismarticle'] as $key) {
            $node = $content[$key] ?? null;
            if (is_array($node) === true && isset($node['frms']) === true && is_array($node['frms']) === true) {
                return $node['frms'];
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $frames
     * @return array<string, mixed>|null
     */
    private function filterArticleData(array $frames): ?array
    {
        foreach ($frames as $frame) {
            if (is_array($frame) === false || ($frame['id'] ?? null) !== self::ARTICLE_FRAME_ID) {
                continue;
            }

            $mods = $frame['mods'] ?? null;
            if (is_array($mods) === false) {
                return null;
            }

            foreach ($mods as $mod) {
                if (is_array($mod) === true && ($mod['id'] ?? null) === self::ARTICLE_MODULE_ID) {
                    /** @var array<string, mixed> $mod */
                    return $mod;
                }
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $article
     */
    private function extractAuthors(array $article): string
    {
        $contributors = $article['cntrbGrp'] ?? null;
        if (is_array($contributors) === false || $contributors === []) {
            return '';
        }

        $firstGroup = $contributors[0];
        if (is_array($firstGroup) === false) {
            return '';
        }

        $authorList = $firstGroup['contributors'] ?? null;
        if (is_array($authorList) === false) {
            return '';
        }

        $names = [];
        foreach ($authorList as $author) {
            if (is_array($author) === false) {
                continue;
            }

            $name = trim(self::stringValue($author['displayName'] ?? null));
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return implode(', ', $names);
    }

    /**
     * @param array<mixed> $body
     */
    private function renderArticleBody(array $body): string
    {
        $content = '';

        foreach ($body as $block) {
            if (is_array($block) === false) {
                continue;
            }

            $type = self::stringValue($block['type'] ?? null);
            $cntnt = $block['cntnt'] ?? null;

            if ($type === 'inline') {
                if (is_array($cntnt) === true) {
                    $content .= $this->renderInlineModule($cntnt);
                }
                continue;
            }

            $markup = is_array($cntnt) === true ? self::stringValue($cntnt['mrkup'] ?? null) : '';
            if ($markup === '') {
                continue;
            }

            $content .= match ($type) {
                'p' => '<p>' . $markup . '</p>',
                'h2' => '<h2>' . $markup . '</h2>',
                'ul' => $markup . '<hr>',
                default => '',
            };
        }

        return $content !== '' ? break_annoying_html_tags($content) : '';
    }

    /**
     * @param array<mixed> $module
     */
    private function renderInlineModule(array $module): string
    {
        return match (self::stringValue($module['cmsType'] ?? null)) {
            'image' => $this->renderImage($module, 'image'),
            'imagegroup' => $this->renderImageGroup($module),
            'editorsNote' => $this->renderEditorsNote($module),
            'listicle' => $this->renderListicle($module),
            'photogallery' => $this->renderPhotoGallery($module),
            'video' => $this->renderImage($module, 'video'),
            'pullquote' => $this->renderPullQuote($module),
            default => '',
        };
    }

    /**
     * @param array<mixed> $module
     */
    private function renderEditorsNote(array $module): string
    {
        $note = trim(self::stringValue($module['note'] ?? null));

        return $note !== '' ? '<p><em>' . $note . '</em></p>' : '';
    }

    /**
     * @param array<mixed> $module
     */
    private function renderImage(array $module, string $imageType): string
    {
        $image = $module['image'] ?? null;
        if (is_array($image) === false) {
            return '';
        }

        $imageSrc = self::stringValue($image['src'] ?? null);
        if ($imageSrc === '') {
            return '';
        }

        if ($imageType === 'video') {
            $imageAlt = self::stringValue($image['altText'] ?? null);
            $credit = self::stringValue($module['credit'] ?? null);
            $caption = trim(self::stringValue($module['description'] ?? null) . ' Video can be watched on the article page.');
        } else {
            $imageAlt = self::stringValue($module['alt'] ?? null);
            if ($imageAlt === '') {
                $imageAlt = self::stringValue($image['altText'] ?? null);
            }
            $credit = self::stringValue($image['crdt'] ?? null);
            $caption = self::stringValue($module['caption'] ?? null);
            if ($caption === '') {
                $caption = self::stringValue($image['dsc'] ?? null);
            }
        }

        return $this->figure($imageSrc, $imageAlt, trim($caption . ' ' . $credit));
    }

    /**
     * @param array<mixed> $module
     */
    private function renderImageGroup(array $module): string
    {
        $images = $module['images'] ?? null;
        if (is_array($images) === false) {
            return '';
        }

        $html = '';
        foreach ($images as $image) {
            if (is_array($image) === true) {
                $html .= $this->renderImage($image, 'imagegroup');
            }
        }

        return $html;
    }

    /**
     * @param array<mixed> $module
     */
    private function renderListicle(array $module): string
    {
        $html = '';

        $title = trim(self::stringValue($module['title'] ?? null));
        if ($title !== '') {
            $html .= '<h2>' . e($title) . '</h2>';
        }

        $image = $module['image'] ?? null;
        if (is_array($image) === true) {
            $cmsType = self::stringValue($image['cmsType'] ?? null);
            $html .= $this->renderImage($image, $cmsType !== '' ? $cmsType : 'image');
        }

        $text = trim(self::stringValue($module['text'] ?? null));
        if ($text !== '') {
            $html .= '<p>' . $text . '</p>';
        }

        return $html;
    }

    /**
     * @param array<mixed> $module
     */
    private function renderPhotoGallery(array $module): string
    {
        $media = $module['media'] ?? null;
        if (is_array($media) === false) {
            return '';
        }

        $html = '';
        foreach ($media as $image) {
            if (is_array($image) === false) {
                continue;
            }

            $img = $image['img'] ?? null;
            if (is_array($img) === false) {
                continue;
            }

            $imageSrc = self::stringValue($img['src'] ?? null);
            if ($imageSrc === '') {
                continue;
            }

            $captionData = $image['caption'] ?? null;
            $caption = is_array($captionData) === true ? self::stringValue($captionData['text'] ?? null) : '';
            $credit = is_array($captionData) === true ? self::stringValue($captionData['credit'] ?? null) : '';

            $html .= $this->figure($imageSrc, self::stringValue($img['altText'] ?? null), trim($caption . ' ' . $credit));
        }

        return $html;
    }

    /**
     * @param array<mixed> $module
     */
    private function renderPullQuote(array $module): string
    {
        $quote = self::stringValue($module['quote'] ?? null);
        if ($quote === '') {
            return '';
        }

        $authorName = '';
        $authors = $module['byLineProps']['authors'] ?? null;
        if (is_array($authors) === true) {
            $nameParts = [];
            foreach ($authors as $author) {
                if (is_array($author) === false) {
                    continue;
                }

                $part = trim(self::stringValue($author['displayName'] ?? null) . ', ' . self::stringValue($author['authorDesc'] ?? null), ', ');
                if ($part !== '') {
                    $nameParts[] = $part;
                }
            }
            $authorName = implode(', ', $nameParts);
        }

        $html = '<figure style="' . self::CSS['figure'] . '"><blockquote><p>' . e($quote) . '</p></blockquote>';
        if ($authorName !== '') {
            $html .= '<figcaption style="' . self::CSS['figcaption'] . '">' . e($authorName) . '</figcaption>';
        }

        return $html . '</figure>';
    }

    private function figure(string $src, string $alt, string $caption): string
    {
        if ($src !== '' && $this->shouldEmbedImages() === true) {
            $src = $this->embedImage($src);
        }

        $html = '<figure style="' . self::CSS['figure'] . '"><img src="' . e($src) . '" alt="' . e($alt) . '" style="' . self::CSS['img'] . '">';
        if ($caption !== '') {
            $html .= '<figcaption style="' . self::CSS['figcaption'] . '">' . e($caption) . '</figcaption>';
        }

        return $html . '</figure>';
    }

    private static function stringValue(mixed $value): string
    {
        return is_string($value) === true ? $value : '';
    }
}
