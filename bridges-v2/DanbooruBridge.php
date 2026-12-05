<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;
use function media_embed_mime_from_extension;
use function media_embed_url_to_data_uri;

final class DanbooruBridge extends BridgeAbstract
{
    public const NAME = 'Danbooru';
    public const URI = 'https://danbooru.donmai.us/';
    public const DESCRIPTION = 'Returns images from danbooru.donmai.us search';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    public const CONFIGURATION = [
        'login' => ['required' => true],
        'api_key' => ['required' => true],
    ];

    public const PARAMETERS = [
        'global' => [
            'q' => [
                'name' => 'Query (Tags)',
                'type' => 'text',
                'required' => false,
                'title' => 'Space-separated tags. Danbooru supports: "tag1 tag2" (AND), "tag1 ~tag2" (OR), "-tag" (exclude), "tag*" (wildcard).',
                'exampleValue' => 'cosplay',
            ],
            'l' => [
                'name' => 'Posts limit',
                'type' => 'number',
                'required' => false,
                'title' => 'Maximum number of posts to fetch (API hard limit is 200). Every item carries a base64 image, so keep this modest.',
                'defaultValue' => 10,
            ],
            'min_score' => [
                'name' => 'Minimum score',
                'type' => 'number',
                'required' => false,
                'defaultValue' => 0,
                'exampleValue' => 5,
                'title' => 'Only posts with at least this score. 0 disables the filter.',
            ],
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'defaultValue' => '',
                'values' => [
                    'No proxy' => '',
                    'Cloudflare WARP' => 'cf',
                ],
                'title' => 'Route API requests and image downloads through a server-side profile. Configure PROXY_PROFILE_CF_PROXY_URL first; "No proxy" uses the built-in HTTP client',
            ],
        ],
        0 => [],
    ];

    private const int LIMIT_DEFAULT = 10;
    private const int LIMIT_MAX = 200;
    private const int EMBED_CACHE_TTL = 604800;
    private const int USER_CACHE_TTL = 604800;

    private const string CREDENTIALS_HINT = 'Set login and api_key in the [DanbooruBridge] section of /config/.bridges and restart the container. The API key is generated in your Danbooru profile via the Generate API key button.';

    private const array VARIANT_PRIORITY = ['sample', '360x360', '720x720', '180x180', 'original'];

    private const array CATEGORY_FIELDS = ['tag_string_artist', 'tag_string_character', 'tag_string_copyright'];

    private const array CSS = [
        'img' => 'display:block; float:none; clear:both; max-width:100%; height:auto; margin:12px 0;',
        'link' => 'display:block; float:none; clear:both;',
        'p' => 'margin:8px 0; text-align:left;',
        'meta' => 'margin:8px 0; font-size:13px; text-align:left;',
    ];

    private string $login = '';
    private string $apiKey = '';

    public function collectData(): void
    {
        $this->login = $this->credential('login');
        $this->apiKey = $this->credential('api_key');

        $missing = [];
        if ($this->login === '') {
            $missing[] = 'login';
        }
        if ($this->apiKey === '') {
            $missing[] = 'api_key';
        }

        if ($missing !== []) {
            throwServerException('Danbooru credentials are not configured: ' . implode(', ', $missing) . '. ' . self::CREDENTIALS_HINT);
        }

        $query = $this->normalizeQuery((string) $this->getInput('q'));
        $minScore = (int) ($this->getInput('min_score') ?? 0);
        if ($minScore > 0) {
            $query = trim($query . ' score:>=' . $minScore);
        }

        $limit = max(1, min(self::LIMIT_MAX, (int) ($this->getInput('l') ?? self::LIMIT_DEFAULT)));

        $params = ['limit' => $limit, 'page' => 1];
        if ($query !== '') {
            $params['tags'] = $query;
        }

        $posts = $this->fetchPosts(self::URI . 'posts.json?' . http_build_query($params));

        foreach ($posts as $post) {
            $item = $this->getItemFromElement($post);
            if ($item !== null) {
                $this->items[] = $item;
            }
        }

        if ($this->items === []) {
            if ($query !== '') {
                throwClientException('No posts found for the given tags and filters.');
            }

            throwServerException('No posts returned by the API. The response layout may have changed.');
        }
    }

    public function getName(): string
    {
        $query = $this->normalizeQuery((string) $this->getInput('q'));

        return $query !== '' ? $query : parent::getName();
    }

    public function getURI(): string
    {
        $query = $this->normalizeQuery((string) $this->getInput('q'));

        return $query !== '' ? self::URI . 'posts?tags=' . rawurlencode($query) : parent::getURI();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchPosts(string $url): array
    {
        $body = $this->request($url, 'RSSBridge/1.0 (DanbooruBridge; user #' . $this->userId() . ')');

        try {
            $data = Json::decode($body);
        } catch (\JsonException $e) {
            throwServerException('Invalid JSON response from Danbooru API: ' . $e->getMessage());
        }

        if (is_array($data) === false) {
            throwServerException('Unexpected response structure from Danbooru API');
        }

        if (($data['success'] ?? null) === false) {
            throwServerException('Danbooru API error: ' . self::errorMessage(self::arr($data)));
        }

        $posts = array_values(array_filter($data, is_array(...)));

        /** @var list<array<string, mixed>> $posts */
        return $posts;
    }

    private function getProxyProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, ['cf'], true) === true ? $profile : '';
    }

    private function request(string $url, string $userAgent): string
    {
        $headers = ['Accept' => 'application/json', 'User-Agent' => $userAgent];

        try {
            $profile = $this->getProxyProfile();
            if ($profile !== '') {
                $headers['Authorization'] = 'Basic ' . base64_encode($this->login . ':' . $this->apiKey);

                return getProtectedContents($url, $profile, [
                    'headers' => $headers,
                    'cache_ttl' => self::CACHE_TIMEOUT,
                ]);
            }

            return getContents(
                $url,
                $headers,
                [CURLOPT_USERPWD => $this->login . ':' . $this->apiKey]
            );
        } catch (\HttpException $e) {
            $code = $e->getCode();
            if ($code === 401 || $code === 403) {
                throwServerException(sprintf(
                    'Danbooru rejected the configured credentials for login "%s" (HTTP %d): %s. %s',
                    $this->login,
                    $code,
                    $this->upstreamError($e),
                    self::CREDENTIALS_HINT
                ));
            }

            throw $e;
        }
    }

    private function userId(): string
    {
        $cacheKey = 'user_id_' . md5($this->login);
        $cached = $this->loadCacheValue($cacheKey);
        if (is_int($cached) === true && $cached > 0) {
            return (string) $cached;
        }

        $id = 0;

        try {
            $agent = 'RSSBridge/1.0 (DanbooruBridge; login ' . $this->login . ')';
            $profile = Json::decode($this->request(self::URI . 'profile.json', $agent));
            if (is_array($profile) === true) {
                $id = self::int($profile['id'] ?? null, 0);
            }
        } catch (\HttpException $e) {
            $this->logger?->warning('Danbooru profile lookup failed: ' . $e->getMessage());
        } catch (\JsonException $e) {
            $this->logger?->warning('Danbooru profile response is not valid JSON: ' . $e->getMessage());
        }

        if ($id > 0) {
            $this->saveCacheValue($cacheKey, $id, self::USER_CACHE_TTL);

            return (string) $id;
        }

        return $this->login;
    }

    private function upstreamError(\HttpException $e): string
    {
        $body = $e->response?->getBody() ?? '';
        if ($body === '') {
            return $e->getMessage();
        }

        try {
            $data = Json::decode($body);
        } catch (\JsonException) {
            return $e->getMessage();
        }

        return is_array($data) === true ? self::errorMessage(self::arr($data)) : $e->getMessage();
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>|null
     */
    private function getItemFromElement(array $post): ?array
    {
        $id = self::int($post['id'] ?? null, 0);
        if ($id <= 0) {
            return null;
        }

        $pageUrl = self::URI . 'posts/' . $id;
        $fileUrl = self::str($post['file_url'] ?? null);
        $fileExt = self::str($post['file_ext'] ?? null);

        $variantUrl = $this->pickVariant($post);

        $src = '';
        if ($variantUrl !== '') {
            $profile = $this->getProxyProfile();
            $src = media_embed_url_to_data_uri($variantUrl, $this->cache, self::EMBED_CACHE_TTL, 0, $profile !== '' ? $profile : null, $this->logger, 2);
        }

        $parts = [];

        if ($src !== '') {
            $img = '<img src="' . e($src) . '" alt="Post ' . $id . '" referrerpolicy="origin" style="' . self::CSS['img'] . '" loading="lazy">';
            $parts[] = '<p style="' . self::CSS['p'] . '"><a href="' . e($pageUrl) . '" style="' . self::CSS['link'] . '">' . $img . '</a></p>';
        }

        $width = self::int($post['image_width'] ?? null, 0);
        $height = self::int($post['image_height'] ?? null, 0);
        if ($width > 0 && $height > 0) {
            $parts[] = '<p style="' . self::CSS['meta'] . '"><strong>Dimensions:</strong> ' . $width . '&times;' . $height . '</p>';
        }

        $meta = [];
        $rating = self::str($post['rating'] ?? null);
        if ($rating !== '') {
            $meta[] = 'Rating: ' . e(strtoupper($rating));
        }

        $score = $post['score'] ?? null;
        if (is_array($score) === true) {
            $score = $score['up'] ?? null;
        }
        if (is_numeric($score) === true) {
            $meta[] = 'Score: ' . (int) $score;
        }

        if ($meta !== []) {
            $parts[] = '<p style="' . self::CSS['meta'] . '"><em>' . implode(' &bull; ', $meta) . '</em></p>';
        }

        if ($fileUrl !== '' && $this->isImage($fileUrl, $fileExt) === false) {
            $label = $fileExt !== '' ? strtoupper($fileExt) . ' file' : 'Original file';
            $parts[] = '<p style="' . self::CSS['meta'] . '"><a href="' . e($fileUrl) . '" rel="noopener">' . e($label) . '</a></p>';
        }

        $source = self::str($post['source'] ?? null);
        if (str_starts_with($source, 'https://') === true || str_starts_with($source, 'http://') === true) {
            $parts[] = '<p style="' . self::CSS['meta'] . '"><strong>Source:</strong> <a href="' . e($source) . '" rel="noopener">' . e($source) . '</a></p>';
        }

        $item = [
            'uri' => $pageUrl,
            'uid' => 'danbooru-' . $id,
            'title' => sprintf('Image %d', $id),
            'content' => implode('', $parts),
        ];

        $createdAt = self::str($post['created_at'] ?? null);
        $timestamp = $createdAt !== '' ? strtotime($createdAt) : false;
        if ($timestamp !== false && $timestamp > 0) {
            $item['timestamp'] = $timestamp;
        }

        $categories = [];
        foreach (self::CATEGORY_FIELDS as $field) {
            foreach (explode(' ', self::str($post[$field] ?? null)) as $tag) {
                if ($tag !== '') {
                    $categories[] = $tag;
                }
            }
        }

        if ($categories !== []) {
            $item['categories'] = $categories;
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $post
     */
    private function pickVariant(array $post): string
    {
        $byType = [];
        $variants = self::arr(self::arr($post['media_asset'] ?? null)['variants'] ?? null);

        foreach ($variants as $variant) {
            $variant = self::arr($variant);
            $type = self::str($variant['type'] ?? null);
            $url = self::str($variant['url'] ?? null);
            $ext = self::str($variant['file_ext'] ?? null);

            if ($type === '' || $url === '' || $this->isImage($url, $ext) === false) {
                continue;
            }

            $byType[$type] = $url;
        }

        foreach (self::VARIANT_PRIORITY as $type) {
            if (isset($byType[$type]) === true) {
                return $byType[$type];
            }
        }

        $postExt = self::str($post['file_ext'] ?? null);
        foreach (['large_file_url', 'file_url'] as $field) {
            $url = self::str($post[$field] ?? null);
            if ($url !== '' && $this->isImage($url, $postExt) === true) {
                return $url;
            }
        }

        return self::str($post['preview_file_url'] ?? null);
    }

    private function isImage(string $url, string $ext): bool
    {
        $mime = media_embed_mime_from_extension($ext);

        if ($mime === '') {
            $path = parse_url($url, PHP_URL_PATH);
            $mime = media_embed_mime_from_extension(is_string($path) === true ? pathinfo($path, PATHINFO_EXTENSION) : '');
        }

        return str_starts_with($mime, 'image/');
    }

    private function normalizeQuery(string $query): string
    {
        $query = trim($query);
        if ($query === '') {
            return '';
        }

        $normalized = preg_replace('/[,\s]+/', ' ', $query);

        return trim(is_string($normalized) === true ? $normalized : $query);
    }

    private function credential(string $name): string
    {
        $value = $this->getOption($name);

        if (is_int($value) === true) {
            return (string) $value;
        }

        return trim(self::str($value));
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function errorMessage(array $data): string
    {
        foreach (['message', 'reason', 'error'] as $field) {
            $value = $data[$field] ?? null;
            if (is_string($value) === true && $value !== '') {
                return $value;
            }
        }

        return 'Unknown error';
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

    /**
     * @return array<array-key, mixed>
     */
    private static function arr(mixed $value): array
    {
        return is_array($value) === true ? $value : [];
    }
}
