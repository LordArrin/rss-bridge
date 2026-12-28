<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;

final class InstagramBridge extends BridgeAbstract
{
    public const NAME = 'Instagram';
    public const URI = 'https://www.instagram.com/';
    public const DESCRIPTION = 'Returns the newest images';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const CONFIGURATION = [
        'session_id' => ['required' => false],
        'ds_user_id' => ['required' => false],
        'cache_timeout' => ['required' => false],
    ];

    private const string USER_QUERY_HASH = '58b6785bea111c67129decbe6a448951';
    private const string TAG_QUERY_HASH = '9b498c08113f1e09617a1703c22b2f32';
    private const int USER_CACHE_TTL = 86400;
    private const string IG_APP_ID = '936619743392459';

    public const PARAMETERS = [
        'Username' => [
            'u' => ['name' => 'username', 'exampleValue' => 'aesoprockwins', 'required' => true],
        ],
        'Hashtag' => [
            'h' => ['name' => 'hashtag', 'exampleValue' => 'beautifulday', 'required' => true],
        ],
        'Location' => [
            'l' => ['name' => 'location', 'exampleValue' => 'london', 'required' => true],
        ],
        'global' => [
            'media_type' => [
                'name' => 'Media type',
                'type' => 'list',
                'values' => [
                    'All' => 'all',
                    'Video' => 'video',
                    'Picture' => 'picture',
                    'Multiple' => 'multiple',
                ],
                'defaultValue' => 'all',
            ],
            'direct_links' => [
                'name' => 'Use direct media links',
                'type' => 'checkbox',
            ],
        ],
    ];

    private bool $fallbackMode = false;

    public function getCacheTimeout(): int
    {
        $custom = (int) $this->getOption('cache_timeout');

        return $custom > 0 ? $custom : parent::getCacheTimeout();
    }

    public function getName(): string
    {
        $username = $this->getInput('u');

        return is_string($username) === true ? $username . ' - Instagram' : parent::getName();
    }

    public function getURI(): string
    {
        $username = $this->getInput('u');
        if (is_string($username) === true) {
            return self::URI . urlencode($username) . '/';
        }
        $hashtag = $this->getInput('h');
        if (is_string($hashtag) === true) {
            return self::URI . 'explore/tags/' . urlencode($hashtag);
        }
        $location = $this->getInput('l');
        if (is_string($location) === true) {
            return self::URI . 'explore/locations/' . urlencode($location);
        }

        return parent::getURI();
    }

    public function collectData(): void
    {
        $directLink = $this->getInput('direct_links') === true;
        $data = $this->getInstagramJSON($this->getURI());
        if (is_array($data) === false) {
            return;
        }

        $edges = $this->mediaEdges($data);

        foreach ($edges as $edge) {
            if (is_array($edge) === false) {
                continue;
            }

            $media = $this->fallbackMode === true ? ($edge['shortcode_media'] ?? null) : ($edge['node'] ?? null);
            if (is_array($media) === false) {
                continue;
            }

            $typename = (string) ($media['__typename'] ?? '');
            $filter = (string) $this->getInput('media_type');
            if (
                ($filter === 'video' && ($typename !== 'GraphVideo' || ($media['is_video'] ?? false) !== true))
                || ($filter === 'picture' && $typename !== 'GraphImage')
                || ($filter === 'multiple' && $typename !== 'GraphSidecar')
            ) {
                continue;
            }

            $shortcode = (string) ($media['shortcode'] ?? '');
            if ($shortcode === '') {
                continue;
            }

            $uri = self::URI . 'p/' . $shortcode . '/';
            $textContent = $this->getTextContent($media);
            $isVideo = ($media['is_video'] ?? false) === true;
            $title = $this->truncateTitle(($isVideo === true ? '▶ ' : '') . $textContent);

            $mediaURI = self::URI . 'p/' . $shortcode . '/media?size=l';
            if ($directLink === true) {
                $mediaURI = (string) ($media['display_url'] ?? '');
            }

            $item = [
                'uri' => $uri,
                'uid' => $shortcode,
                'title' => $title,
                'timestamp' => (int) ($media['taken_at_timestamp'] ?? time()),
            ];

            $owner = $media['owner']['username'] ?? null;
            if (is_string($owner) === true) {
                $item['author'] = $owner;
            }

            $item['content'] = $this->buildContent($typename, $uri, $title, $media, $mediaURI, $textContent);
            $item['enclosures'] = $this->buildEnclosures($typename, $media, $mediaURI, $directLink);
            if ($typename === 'GraphVideo') {
                $item['thumbnail'] = $mediaURI;
            }

            $this->items[] = $item;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int, mixed>
     */
    private function mediaEdges(array $data): array
    {
        if (is_string($this->getInput('u')) === true) {
            if ($this->fallbackMode === true) {
                $edges = $data['context']['graphql_media'] ?? [];
            } else {
                $edges = $data['data']['user']['edge_owner_to_timeline_media']['edges'] ?? [];
            }
        } elseif (is_string($this->getInput('h')) === true) {
            $edges = $data['data']['hashtag']['edge_hashtag_to_media']['edges'] ?? [];
        } elseif (is_string($this->getInput('l')) === true) {
            $edges = $data['entry_data']['LocationsPage'][0]['graphql']['location']['edge_location_to_media']['edges'] ?? [];
        } else {
            throwServerException('Unknown context: ' . (string) $this->queriedContext);
        }

        return is_array($edges) === true ? $edges : [];
    }

    private function truncateTitle(string $title): string
    {
        $wrapped = wordwrap($title, 120);
        $pos = strpos($wrapped, "\n");

        return $pos !== false ? substr($title, 0, $pos) . '...' : $title;
    }

    /**
     * @param array<string, mixed> $media
     */
    private function buildContent(string $typename, string $uri, string $title, array $media, string $mediaURI, string $textContent): string
    {
        $linked = nl2br($this->linkify(htmlspecialchars($textContent, ENT_NOQUOTES)));

        if ($typename === 'GraphSidecar') {
            $content = '';
            foreach ($media['edge_sidecar_to_children']['edges'] ?? [] as $child) {
                $node = is_array($child) === true ? ($child['node'] ?? null) : null;
                if (is_array($node) === false) {
                    continue;
                }
                if (($node['is_video'] ?? false) === true) {
                    $videoUrl = (string) ($node['video_url'] ?? '');
                    $content .= '<video controls><source src="' . e($videoUrl) . '" type="video/mp4"></video><br>';
                } else {
                    $displayUrl = (string) ($node['display_url'] ?? '');
                    $content .= '<a href="' . e($displayUrl) . '" target="_blank"><img src="' . e($displayUrl) . '" alt="' . e($title) . '"></a><br>';
                }
            }

            return $content . '<br>' . $linked;
        }

        if ($typename === 'GraphVideo') {
            $videoUrl = (string) ($media['video_url'] ?? '');

            return '<video controls><source src="' . e($videoUrl) . '" poster="' . e($mediaURI) . '" type="video/mp4"><img src="' . e($mediaURI) . '" alt=""></video><br><br>' . $linked;
        }

        return '<a href="' . e($uri) . '" target="_blank"><img src="' . e($mediaURI) . '" alt="' . e($title) . '"></a><br><br>' . $linked;
    }

    /**
     * @param array<string, mixed> $media
     * @return list<string>
     */
    private function buildEnclosures(string $typename, array $media, string $mediaURI, bool $directLink): array
    {
        if ($typename === 'GraphSidecar') {
            $enclosures = [];
            foreach ($media['edge_sidecar_to_children']['edges'] ?? [] as $child) {
                $node = is_array($child) === true ? ($child['node'] ?? null) : null;
                if (is_array($node) === false) {
                    continue;
                }
                $url = ($node['is_video'] ?? false) === true ? (string) ($node['video_url'] ?? '') : (string) ($node['display_url'] ?? '');
                if ($url !== '' && in_array($url, $enclosures, true) === false) {
                    $enclosures[] = $url;
                }
            }

            return $enclosures;
        }

        if ($typename === 'GraphVideo' && $directLink === true) {
            $videoUrl = (string) ($media['video_url'] ?? '');

            return $videoUrl !== '' ? [$videoUrl] : [];
        }

        return [$mediaURI];
    }

    private function linkify(string $text): string
    {
        $result = preg_replace('/\@([\w.]+)/', '<a href="https://www.instagram.com/$1">@$1</a>', $text);
        $result = is_string($result) === true ? preg_replace('/#([\w.]+)/u', '<a href="https://www.instagram.com/explore/tags/$1">#$1</a>', $result) : $text;

        return is_string($result) === true ? $result : $text;
    }

    /**
     * @param array<string, mixed> $media
     */
    private function getTextContent(array $media): string
    {
        $text = $media['edge_media_to_caption']['edges'][0]['node']['text'] ?? null;

        return is_string($text) === true && trim($text) !== '' ? trim($text) : '(no text)';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getInstagramJSON(string $uri): ?array
    {
        $this->fallbackMode = false;

        $username = $this->getInput('u');
        if (is_string($username) === true) {
            try {
                $userId = $this->getInstagramUserId($username);
                if ($userId !== null) {
                    $variables = json_encode(['id' => $userId, 'first' => 10], JSON_THROW_ON_ERROR);
                    $data = $this->getContents(self::URI . 'graphql/query/?query_hash=' . self::USER_QUERY_HASH . '&variables=' . urlencode($variables));
                } else {
                    $data = $this->getInstagramJSONFallback($username);
                }
            } catch (\HttpException) {
                $data = $this->getInstagramJSONFallback($username);
            }

            return $this->decode($data);
        }

        $hashtag = $this->getInput('h');
        if (is_string($hashtag) === true) {
            $variables = json_encode(['tag_name' => $hashtag, 'first' => 10], JSON_THROW_ON_ERROR);
            $data = $this->getContents(self::URI . 'graphql/query/?query_hash=' . self::TAG_QUERY_HASH . '&variables=' . urlencode($variables));

            return $this->decode($data);
        }

        $html = getContents($uri);
        if (preg_match('/window\._sharedData = (.*);<\/script>/', $html, $matches) === 1) {
            return $this->decode($matches[1]);
        }

        return null;
    }

    private function getInstagramJSONFallback(string $username): string
    {
        $this->fallbackMode = true;
        $htmlString = $this->getContents(self::URI . $username . '/embed/');
        $html = parseHtmlFragment($htmlString);
        $script = $html?->querySelector('body script:nth-of-type(4)');
        $jsCode = $script !== null ? (string) $script->textContent : '';

        if (preg_match('#"contextJSON":"(.*)"}\]\],\["NavigationMetrics"#m', $jsCode, $matches) === 1) {
            $data = stripcslashes($matches[1]);
            $data = preg_replace('/(?<!\\\\)u[0-9A-Fa-f]{4}/', '\\\\$0', $data);

            return is_string($data) === true ? $data : '';
        }

        return '';
    }

    private function getInstagramUserId(string $username): ?string
    {
        if (is_numeric($username) === true) {
            return $username;
        }

        $cacheKey = 'user_id_' . $username;
        $cached = $this->loadCacheValue($cacheKey);
        if (is_string($cached) === true && $cached !== '') {
            return $cached;
        }

        $data = $this->getContents(self::URI . 'web/search/topsearch/?query=' . urlencode($username));
        $decoded = $this->decode($data);
        if (is_array($decoded) === false) {
            return null;
        }

        foreach ($decoded['users'] ?? [] as $user) {
            $name = is_array($user) === true ? ($user['user']['username'] ?? null) : null;
            if (is_string($name) === true && strtolower($name) === strtolower($username)) {
                $pk = (string) ($user['user']['pk'] ?? '');
                if ($pk !== '') {
                    $this->saveCacheValue($cacheKey, $pk, self::USER_CACHE_TTL);

                    return $pk;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $data): ?array
    {
        if ($data === '') {
            return null;
        }

        try {
            $decoded = Json::decode($data);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) === true ? $decoded : null;
    }

    private function getContents(string $uri): string
    {
        $headers = ['x-ig-app-id: ' . self::IG_APP_ID];

        $sessionId = $this->getOption('session_id');
        $dsUserId = $this->getOption('ds_user_id');
        if (is_string($sessionId) === true && $sessionId !== '' && is_string($dsUserId) === true && $dsUserId !== '') {
            $headers[] = 'cookie: sessionid=' . $sessionId . '; ds_user_id=' . $dsUserId;
        }

        return getContents($uri, $headers);
    }
}
