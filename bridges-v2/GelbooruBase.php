<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;

abstract class GelbooruBase extends BridgeAbstract
{
    public const NAME = 'Gelbooru';
    public const URI = 'https://gelbooru.com/';
    public const DESCRIPTION = 'Base bridge for Gelbooru-based imageboards';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 1800;

    public const PARAMETERS = [
        'global' => [
            't' => [
                'name' => 'Tags',
                'type' => 'text',
                'exampleValue' => 'solo',
                'title' => 'Tags to search for, separated by spaces or commas',
            ],
            'l' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => 100,
                'exampleValue' => 100,
                'title' => 'How many posts to retrieve (hard limit of 1000)',
            ],
        ],
        '' => [],
    ];

    private const int LIMIT_DEFAULT = 100;
    private const int LIMIT_MAX = 1000;

    protected const array CSS = [
        'img' => 'display:block; float:none; clear:both; max-width:100%; height:auto; margin:8px 0;',
        'link' => 'display:block; float:none; clear:both;',
        'meta' => 'margin:8px 0; font-size:13px; text-align:left;',
    ];

    public function collectData(): void
    {
        $content = getContents($this->getFullURI());

        if ($content === '') {
            throwServerException('Empty response from the imageboard API');
        }

        $this->processResponse($content);

        if ($this->items === []) {
            throwClientException('No posts found for the given criteria. Check your tags.');
        }
    }

    protected function getFullURI(): string
    {
        $params = [
            'page' => 'dapi',
            's' => 'post',
            'q' => 'index',
            'json' => 1,
            'pid' => 0,
            'limit' => max(1, min(self::LIMIT_MAX, self::int($this->getInput('l'), self::LIMIT_DEFAULT))),
            'tags' => $this->searchTags(),
        ];

        foreach ($this->apiParams() as $name => $value) {
            if ($value !== '') {
                $params[$name] = $value;
            }
        }

        return $this->getURI() . 'index.php?' . http_build_query($params);
    }

    protected function searchTags(): string
    {
        return $this->normalizeQuery(self::str($this->getInput('t')));
    }

    /**
     * Site-specific query parameters (credentials, tokens). Empty by default.
     *
     * @return array<string, string>
     */
    protected function apiParams(): array
    {
        return [];
    }

    protected function processResponse(string $content): void
    {
        try {
            $data = Json::decode($content, false);
        } catch (\JsonException $e) {
            throwServerException('Invalid JSON response from API: ' . $e->getMessage());
        }

        foreach ($this->extractPosts($data) as $post) {
            $item = $this->getItemFromElement($post);
            if ($item !== []) {
                $this->items[] = $item;
            }
        }
    }

    /**
     * @return list<\stdClass>
     */
    protected function extractPosts(mixed $data): array
    {
        $posts = $data instanceof \stdClass ? ($data->post ?? []) : $data;

        if ($posts instanceof \stdClass) {
            $posts = [$posts];
        }

        if (is_array($posts) === false) {
            return [];
        }

        $list = [];
        foreach ($posts as $post) {
            if ($post instanceof \stdClass === true) {
                $list[] = $post;
            }
        }

        return $list;
    }

    protected function buildThumbnailURI(\stdClass $element): string
    {
        $hash = self::str($element->md5 ?? null);
        if ($hash === '') {
            $hash = self::str($element->hash ?? null);
        }

        $directory = $element->directory ?? null;
        $dir = is_int($directory) === true ? (string) $directory : self::str($directory);

        if ($hash === '' || $dir === '') {
            return '';
        }

        return $this->getURI() . 'thumbnails/' . $dir . '/thumbnail_' . $hash . '.jpg';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getItemFromElement(\stdClass $element): array
    {
        $postId = self::int($element->id ?? null, 0);
        if ($postId <= 0) {
            return [];
        }

        $uri = $this->getURI() . 'index.php?page=post&s=view&id=' . $postId;
        $title = sprintf('%s | %d', $this->getName(), $postId);
        $tags = self::str($element->tags ?? null);
        $author = self::str($element->owner ?? null);

        $imageUrl = self::str($element->preview_url ?? null);
        if ($imageUrl === '') {
            $imageUrl = $this->buildThumbnailURI($element);
        }
        if ($imageUrl === '') {
            $imageUrl = self::str($element->sample_url ?? null);
        }
        if ($imageUrl === '') {
            $imageUrl = self::str($element->file_url ?? null);
        }

        $item = [
            'uri' => $uri,
            'title' => $title,
            'content' => $this->buildContent($element, $imageUrl, $uri, $title, $tags),
            'author' => $author !== '' ? $author : 'unknown',
        ];

        $timestamp = $this->getTimestamp($element);
        if ($timestamp !== null) {
            $item['timestamp'] = $timestamp;
        }

        $categories = self::tagList($tags);
        if ($categories !== []) {
            $item['categories'] = $categories;
        }

        return $item;
    }

    protected function buildContent(\stdClass $element, string $imageUrl, string $uri, string $title, string $tags): string
    {
        $meta = [];

        $width = self::int($element->width ?? null, 0);
        $height = self::int($element->height ?? null, 0);
        if ($width > 0 && $height > 0) {
            $meta[] = '<strong>Dimensions:</strong> ' . $width . '&times;' . $height;
        }

        if ($tags !== '') {
            $meta[] = '<strong>Tags:</strong> ' . e($tags);
        }

        $source = self::sourceLine(self::str($element->source ?? null));
        if ($source !== '') {
            $meta[] = $source;
        }

        return self::imageLink($imageUrl, $uri, $title) . self::metaBlock($meta);
    }

    protected static function imageLink(string $imageUrl, string $uri, string $title): string
    {
        if ($imageUrl === '') {
            return '';
        }

        $img = '<img src="' . e($imageUrl) . '" alt="' . e($title) . '" style="' . self::CSS['img'] . '" loading="lazy">';

        return '<p style="' . self::CSS['meta'] . '"><a href="' . e($uri) . '" style="' . self::CSS['link'] . '">' . $img . '</a></p>';
    }

    /**
     * @param list<string> $meta
     */
    protected static function metaBlock(array $meta): string
    {
        if ($meta === []) {
            return '';
        }

        return '<p style="' . self::CSS['meta'] . '">' . implode('<br>', $meta) . '</p>';
    }

    protected static function sourceLine(string $source): string
    {
        $source = trim($source);
        if ($source === '') {
            return '';
        }

        if (str_starts_with($source, 'https://') === true || str_starts_with($source, 'http://') === true) {
            return '<strong>Source:</strong> <a href="' . e($source) . '" rel="noopener">' . e($source) . '</a>';
        }

        return '<strong>Source:</strong> ' . e($source);
    }

    protected function getTimestamp(\stdClass $element): ?int
    {
        $change = self::int($element->change ?? null, 0);
        if ($change > 0) {
            return $change;
        }

        $createdAt = $element->created_at ?? null;

        if (is_int($createdAt) === true) {
            return $createdAt > 0 ? $createdAt : null;
        }

        if (is_string($createdAt) === true && $createdAt !== '') {
            if (is_numeric($createdAt) === true) {
                $numeric = (int) $createdAt;

                return $numeric > 0 ? $numeric : null;
            }

            $parsed = strtotime($createdAt);

            return $parsed !== false && $parsed > 0 ? $parsed : null;
        }

        return null;
    }

    protected function normalizeQuery(string $query): string
    {
        $normalized = preg_replace('/\s+/', ' ', str_replace(',', ' ', $query));

        return trim(is_string($normalized) === true ? $normalized : $query);
    }

    /**
     * @return list<string>
     */
    protected static function tagList(string $tags): array
    {
        if ($tags === '') {
            return [];
        }

        $list = [];
        foreach (explode(' ', $tags) as $tag) {
            if ($tag !== '' && str_contains($tag, ':') === false) {
                $list[] = $tag;
            }
        }

        return $list;
    }

    protected static function str(mixed $value): string
    {
        return is_string($value) === true ? $value : '';
    }

    protected static function int(mixed $value, int $default): int
    {
        if (is_int($value) === true) {
            return $value;
        }

        return is_string($value) === true && is_numeric($value) === true ? (int) $value : $default;
    }
}
