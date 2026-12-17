<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;

abstract class MoebooruBase extends BridgeAbstract
{
    public const CACHE_TIMEOUT = 1800;

    public const PARAMETERS = [
        '' => [
            'tags' => [
                'name' => 'Tags',
                'type' => 'text',
                'required' => false,
                'exampleValue' => 'rating:safe',
                'title' => 'Space-separated tag search query. Supports meta-tags like rating:safe, rating:questionable, rating:explicit, order:score, order:mpixels, user:username, etc.',
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'required' => false,
                'defaultValue' => 10,
                'exampleValue' => 10,
                'title' => 'Number of posts to fetch (api limit is 100)',
            ],
            'image_size' => [
                'name' => 'Image size',
                'type' => 'list',
                'values' => [
                    'Sample (optimized)' => 'sample',
                    'Original (full resolution)' => 'original',
                ],
                'defaultValue' => 'sample',
                'title' => 'Which image version to embed in the feed',
            ],
            'min_score' => [
                'name' => 'Minimum score',
                'type' => 'number',
                'required' => false,
                'defaultValue' => 0,
                'exampleValue' => 5,
                'title' => 'Filter out posts below this score (0 = no filter)',
            ],
            'include_tags' => [
                'name' => 'Include tags in title',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Append first tags to post title for quick filtering at a glance',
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
                'title' => 'Download images and embed them as data URIs in the feed. Auto enables this whenever a proxy profile is selected',
            ],
        ],
    ];

    private const int LIMIT_DEFAULT = 10;
    private const int LIMIT_MAX = 100;
    private const int TITLE_TAGS_MAX = 5;
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';
    private const int SOURCE_DISPLAY_MAX = 60;
    private const string DEFAULT_PROXY_PROFILE = 'direct';
    private const int PROXY_TIMEOUT_MS = 120000;

    private const array SKIP_STATUSES = ['deleted', 'flagged', 'pending'];

    private const array RATINGS = [
        's' => 'Safe',
        'q' => 'Questionable',
        'e' => 'Explicit',
    ];

    private const array CSS = [
        'img' => 'display:block; float:none; clear:both; max-width:100%; height:auto; margin:8px 0;',
        'link' => 'display:block; float:none; clear:both;',
        'meta' => 'margin:8px 0; font-size:13px; text-align:left;',
    ];

    abstract protected static function getBaseApiUrl(): string;

    abstract protected static function getPostUrlTemplate(): string;

    abstract protected static function getBaseCategory(): string;

    protected function getProxyProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return $profile === 'cf' ? $profile : self::DEFAULT_PROXY_PROFILE;
    }

    private function activeProxyProfile(): ?string
    {
        $profile = $this->getProxyProfile();

        return $profile === '' || $profile === self::DEFAULT_PROXY_PROFILE ? null : $profile;
    }

    private function shouldEmbedImages(): bool
    {
        $mode = (string) $this->getInput('embed_images');

        return match ($mode) {
            'on' => true,
            'off' => false,
            default => $this->activeProxyProfile() !== null,
        };
    }

    public function collectData(): void
    {
        $tags = trim(self::str($this->getInput('tags')));
        $limit = clamp(self::int($this->getInput('limit'), self::LIMIT_DEFAULT), 1, self::LIMIT_MAX);
        $minScore = self::int($this->getInput('min_score'), 0);
        $includeTags = (bool) $this->getInput('include_tags');
        $embedImages = $this->shouldEmbedImages();

        $imageSize = self::str($this->getInput('image_size'));
        $imageSize = $imageSize === 'original' ? 'original' : 'sample';
        if ($embedImages === true) {
            $imageSize = 'sample';
        }

        $posts = $this->fetchPosts($tags, $limit);
        if ($posts === []) {
            throwClientException('No posts found for the given criteria. Check your tags and filters.');
        }

        foreach ($posts as $post) {
            if (is_array($post) === false) {
                continue;
            }

            if (self::int($post['score'] ?? null, 0) < $minScore) {
                continue;
            }

            if (in_array(self::str($post['status'] ?? null), self::SKIP_STATUSES, true) === true) {
                continue;
            }

            $item = $this->createFeedItem($post, $imageSize, $includeTags, $embedImages);
            if ($item !== null) {
                $this->items[] = $item;
            }
        }

        if ($this->items === []) {
            throwClientException('All posts were filtered out. Try lowering the minimum score or changing your tag query.');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchPosts(string $tags, int $limit): array
    {
        $params = ['limit' => $limit, 'page' => 1];
        if ($tags !== '') {
            $params['tags'] = $tags;
        }

        $url = static::getBaseApiUrl() . '?' . http_build_query($params);
        $profile = $this->activeProxyProfile();

        if ($profile !== null) {
            $response = getProtectedContents($url, $profile, [
                'headers' => ['Accept: application/json'],
                'timeout' => self::PROXY_TIMEOUT_MS,
                'cache_ttl' => static::CACHE_TIMEOUT,
            ]);
        } else {
            $response = getContents($url, ['Accept: application/json']);
        }

        try {
            $posts = Json::decode($response);
        } catch (\JsonException $e) {
            throwServerException('Invalid JSON response from API: ' . $e->getMessage());
        }

        if (is_array($posts) === false) {
            throwServerException('Unexpected response structure from API');
        }

        $posts = array_values(array_filter($posts, is_array(...)));

        /** @var list<array<string, mixed>> $posts */
        return $posts;
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>|null
     */
    private function createFeedItem(array $post, string $imageSize, bool $includeTags, bool $embedImages): ?array
    {
        $id = self::int($post['id'] ?? null, 0);
        if ($id <= 0) {
            return null;
        }

        $author = self::str($post['author'] ?? null);
        $author = $author !== '' ? $author : 'Anonymous';

        $tags = self::tagList(self::str($post['tags'] ?? null));
        $uri = static::getPostUrlTemplate() . $id;

        $title = sprintf('Post #%d by %s', $id, $author);
        if ($includeTags === true && $tags !== []) {
            $title .= ' [' . implode(', ', array_slice($tags, 0, self::TITLE_TAGS_MAX)) . ']';
        }

        $imageUrl = $this->imageUrl($post, $imageSize);
        $ratingText = $this->mapRating(self::str($post['rating'] ?? null));

        $categories = [static::getBaseCategory(), $ratingText];
        foreach ($tags as $tag) {
            if (str_contains($tag, ':') === false) {
                $categories[] = $tag;
            }
        }

        $md5 = self::str($post['md5'] ?? null);

        $item = [
            'title' => $title,
            'uri' => $uri,
            'content' => $this->buildContent($post, $imageUrl, $imageSize, $uri, $ratingText, $embedImages),
            'author' => $author,
            'uid' => $md5 !== '' ? $md5 : (string) $id,
            'categories' => $categories,
        ];

        $createdAt = self::int($post['created_at'] ?? null, 0);
        if ($createdAt > 0) {
            $item['timestamp'] = $createdAt;
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $post
     */
    private function imageUrl(array $post, string $size): string
    {
        $candidates = $size === 'original' ? ['file_url', 'jpeg_url', 'sample_url', 'preview_url'] : ['sample_url', 'jpeg_url', 'file_url', 'preview_url'];

        foreach ($candidates as $key) {
            $url = trim(self::str($post[$key] ?? null));
            if ($url !== '') {
                return $url;
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $post
     */
    private function buildContent(array $post, string $imageUrl, string $imageSize, string $uri, string $ratingText, bool $embedImages): string
    {
        $parts = [];

        if ($imageUrl !== '') {
            $profile = $this->activeProxyProfile();
            $displayUrl = $embedImages === true ? media_embed_url_to_data_uri(
                $imageUrl,
                $this->cache,
                self::EMBED_CACHE_TTL,
                media_embed_parse_size(self::EMBED_MAX_SIZE),
                $profile,
                $this->logger,
                1,
                ['timeout' => self::PROXY_TIMEOUT_MS]
            ) : $imageUrl;

            $alt = 'Post #' . self::int($post['id'] ?? null, 0);
            $img = '<img src="' . e($displayUrl) . '" alt="' . e($alt) . '" style="' . self::CSS['img'] . '" loading="lazy">';
            $parts[] = '<p style="' . self::CSS['meta'] . '"><a href="' . e($uri) . '" style="' . self::CSS['link'] . '">' . $img . '</a></p>';
        }

        $meta = [];
        $meta[] = '<strong>Rating:</strong> ' . e($ratingText);
        $meta[] = '<strong>Score:</strong> ' . e((string) self::int($post['score'] ?? null, 0));

        $width = self::int($post['width'] ?? null, 0);
        $height = self::int($post['height'] ?? null, 0);
        if ($width > 0 && $height > 0) {
            $meta[] = '<strong>Dimensions:</strong> ' . $width . '&times;' . $height;
        }

        if ($imageSize === 'sample') {
            $sampleWidth = self::int($post['sample_width'] ?? null, 0);
            $sampleHeight = self::int($post['sample_height'] ?? null, 0);
            if ($sampleWidth > 0 && $sampleHeight > 0 && ($sampleWidth !== $width || $sampleHeight !== $height)) {
                $meta[] = '<strong>Shown:</strong> ' . $sampleWidth . '&times;' . $sampleHeight;
            }
        }

        $fileSize = self::int($post['file_size'] ?? null, 0);
        if ($fileSize > 0) {
            $sizeText = $this->formatFileSize($fileSize);
            $fileExt = self::str($post['file_ext'] ?? null);
            if ($fileExt !== '') {
                $sizeText .= ' (.' . e($fileExt) . ')';
            }
            $meta[] = '<strong>File size:</strong> ' . $sizeText;
        }

        $source = trim(self::str($post['source'] ?? null));
        if ($source !== '' && (str_starts_with($source, 'https://') === true || str_starts_with($source, 'http://') === true)) {
            $meta[] = '<strong>Source:</strong> <a href="' . e($source) . '" rel="noopener">' . e($this->displayUrl($source)) . '</a>';
        }

        $parts[] = '<p style="' . self::CSS['meta'] . '">' . implode('<br>', $meta) . '</p>';

        return implode('', $parts);
    }

    private function mapRating(string $rating): string
    {
        return self::RATINGS[$rating] ?? 'Unknown';
    }

    private function formatFileSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = max(0, min((int) floor(log(max(1, $bytes), 1024)), count($units) - 1));
        $value = $bytes / (1024 ** $index);

        return number_format($value, $index === 0 ? 0 : 2, '.', '') . ' ' . $units[$index];
    }

    private function displayUrl(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);
        $path = parse_url($url, PHP_URL_PATH);
        $display = (is_string($host) === true ? $host : '') . (is_string($path) === true ? $path : '');

        if ($display === '') {
            $display = $url;
        }

        return mb_strlen($display, 'UTF-8') > self::SOURCE_DISPLAY_MAX ? mb_substr($display, 0, self::SOURCE_DISPLAY_MAX - 3, 'UTF-8') . '...' : $display;
    }

    /**
     * @return list<string>
     */
    private static function tagList(string $tags): array
    {
        if ($tags === '') {
            return [];
        }

        return array_values(array_filter(explode(' ', $tags), static fn(string $tag): bool => $tag !== ''));
    }

    private static function str(mixed $value): string
    {
        return is_string($value) === true ? $value : '';
    }

    private static function int(mixed $value, int $default): int
    {
        if (is_int($value) === true) {
            return $value;
        }

        return is_string($value) === true && is_numeric($value) === true ? (int) $value : $default;
    }
}
