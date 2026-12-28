<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;
use RSSBridge\VKClient;

use function e;
use function strip_invisible_unicode;
use function urljoin;

final class VkVideoBridge extends BridgeAbstract
{
    public const NAME = 'VK Video';
    public const URI = 'https://vkvideo.ru';
    public const DESCRIPTION = 'Returns videos from a VK Video channel or playlist';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    private const string USER_AGENT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
    private const string CHANNEL_REGEX = '#vkvideo\.ru/(@[\w.]+)#';
    private const string PLAYLIST_REGEX = '#vkvideo\.ru/playlist/([\d_-]+)#';
    private const int MAX_IMAGE_WIDTH = 1600;
    private const int API_DENIAL_TTL = 3600;

    public const PARAMETERS = [
        'Channel' => [
            'u' => [
                'name' => 'Channel',
                'exampleValue' => '@thoisoi',
                'required' => true,
            ],
        ],
        'Playlist' => [
            'p' => [
                'name' => 'Playlist',
                'exampleValue' => '-142758151_-4',
                'required' => true,
            ],
        ],
        'global' => [
            'skip_description' => [
                'name' => 'Skip full video description',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Hide full video description (hashtags will still be extracted)',
            ],
        ],
    ];

    private string $feedName = '';
    private string $feedIcon = '';
    private ?VKClient $vkClient = null;

    public function getName(): string
    {
        return $this->feedName !== '' ? $this->feedName : parent::getName();
    }

    public function getURI(): string
    {
        $channel = trim((string) $this->getInput('u'));
        if ($channel !== '') {
            return self::URI . '/' . $this->extractChannelHandle($channel);
        }

        $playlist = trim((string) $this->getInput('p'));
        return $playlist !== '' ? self::URI . '/playlist/' . $this->extractPlaylistId($playlist) : parent::getURI();
    }

    public function getIcon(): string
    {
        return $this->feedIcon !== '' ? $this->feedIcon : parent::getIcon();
    }

    public function collectData(): void
    {
        $skipDescription = (bool) $this->getInput('skip_description');

        $videos = $this->collectViaApi();
        $keepPageOrder = false;
        if ($videos === []) {
            $videos = $this->collectViaHtml();
            $keepPageOrder = trim((string) $this->getInput('u')) === '';
        }

        if ($videos === []) {
            throwServerException('No videos found. The channel or playlist may be empty, private or unavailable.');
        }

        $items = [];
        foreach ($videos as $video) {
            if (isset($items[$video['uid']]) === true) {
                continue;
            }

            $items[$video['uid']] = $this->renderItem($video, $skipDescription);
        }

        $items = array_values($items);
        if ($keepPageOrder === false) {
            usort($items, static fn(array $a, array $b): int => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));
        }

        $this->items = $items;
    }

    private function vk(): VKClient
    {
        if ($this->vkClient === null) {
            if ($this->cache === null || $this->logger === null) {
                throwServerException('Cache and logger services are required for VK API requests.');
            }

            $this->vkClient = new VKClient($this->cache, $this->logger);
        }

        return $this->vkClient;
    }

    /**
     * @return list<array{uri: string, uid: string, title: string, description: string, thumbnail: string, timestamp: int|null, author: string, duration: int|null, views: int|null}>
     */
    private function collectViaApi(): array
    {
        $target = $this->targetKey();
        $denialKey = 'api_denied_' . $target;
        if ($this->loadCacheValue($denialKey) === true) {
            return [];
        }

        try {
            $client = $this->vk();
            if ($client->hasToken() === false) {
                return [];
            }

            $channel = trim((string) $this->getInput('u'));
            if ($channel !== '') {
                $owner = $client->resolveOwner(ltrim($this->extractChannelHandle($channel), '@'));
                $this->feedName = $owner['name'];
                $this->feedIcon = $owner['iconUrl'] ?? '';
                $response = $client->fetchVideos($owner['ownerId']);
            } else {
                $parts = $this->splitPlaylistId($this->extractPlaylistId(trim((string) $this->getInput('p'))));
                if ($parts === null) {
                    return [];
                }

                $response = $client->fetchVideos($parts[0], $parts[1]);
            }
        } catch (\HttpException $e) {
            $this->saveCacheValue($denialKey, true, self::API_DENIAL_TTL);
            $this->logger?->info('vkvideo: API path unavailable for ' . $target . ', falling back to HTML: ' . $e->getMessage());

            return [];
        }

        $videos = [];
        foreach ($response['items'] as $video) {
            $normalized = $this->normalizeApiVideo($video);
            if ($normalized !== null) {
                $videos[] = $normalized;
            }
        }

        return $videos;
    }

    /**
     * @param array<string, mixed> $video
     * @return array{uri: string, uid: string, title: string, description: string, thumbnail: string, timestamp: int|null, author: string, duration: int|null, views: int|null}|null
     */
    private function normalizeApiVideo(array $video): ?array
    {
        $ownerId = $video['owner_id'] ?? null;
        $id = $video['id'] ?? null;
        if (is_int($ownerId) === false || is_int($id) === false || $id === 0) {
            return null;
        }

        $uid = 'vk:video' . $ownerId . '_' . $id;
        $uri = self::URI . '/video' . $ownerId . '_' . $id;
        $accessKey = $this->str($video, 'access_key');
        if ($accessKey !== '') {
            $uri .= '?access_key=' . rawurlencode($accessKey);
        }

        $date = $video['date'] ?? null;
        $images = $video['image'] ?? [];

        return [
            'uri' => $uri,
            'uid' => $uid,
            'title' => $this->str($video, 'title'),
            'description' => $this->str($video, 'description'),
            'thumbnail' => $this->largestImage(is_array($images) === true ? $images : []),
            'timestamp' => is_int($date) === true && $date > 0 ? $date : null,
            'author' => '',
            'duration' => $this->nonNegativeInt($video, 'duration'),
            'views' => $this->nonNegativeInt($video, 'views'),
        ];
    }

    /**
     * @return list<array{uri: string, uid: string, title: string, description: string, thumbnail: string, timestamp: int|null, author: string, duration: int|null, views: int|null}>
     */
    private function collectViaHtml(): array
    {
        $url = $this->getURI();
        $dom = getSimpleHTMLDOM($url, [], [CURLOPT_USERAGENT => self::USER_AGENT]);
        $gallery = $this->extractVideoGallery($dom);
        if ($gallery === null) {
            throwServerException('Could not find video data on the page. VK Video may have changed their page structure.');
        }

        $isChannel = trim((string) $this->getInput('u')) !== '';
        if ($isChannel === true) {
            $this->feedName = $this->decodeEntities($this->str($gallery, 'name'));
        } else {
            $heading = $dom->querySelector('h1');
            $this->feedName = $heading !== null ? trim($heading->textContent ?? '') : '';
        }

        $hrefs = $this->videoHrefs($dom);
        $videos = [];

        foreach ($this->filterArrays($gallery['video'] ?? []) as $index => $entry) {
            $normalized = $this->normalizeHtmlVideo($entry, $hrefs, $index);
            if ($normalized !== null) {
                $videos[] = $normalized;
            }
        }

        return $videos;
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string> $hrefs
     * @return array{uri: string, uid: string, title: string, description: string, thumbnail: string, timestamp: int|null, author: string, duration: int|null, views: int|null}|null
     */
    private function normalizeHtmlVideo(array $entry, array $hrefs, int $index): ?array
    {
        $uri = $this->str($entry, 'contentUrl');
        if ($uri === '') {
            $uri = $this->str($entry, 'url');
        }

        if ($uri === '' || $this->videoId($uri) === null) {
            $uri = isset($hrefs[$index]) === true ? urljoin(self::URI, $hrefs[$index]) : '';
        }

        if ($uri === '') {
            return null;
        }

        $id = $this->videoId($uri);
        $description = preg_replace('/<br\s*\/?>/i', "\n", $this->str($entry, 'description')) ?? '';

        $uploadDate = $this->str($entry, 'datePublished');
        if ($uploadDate === '') {
            $uploadDate = $this->str($entry, 'uploadDate');
        }
        $timestamp = $uploadDate !== '' ? strtotime($uploadDate) : false;

        return [
            'uri' => $uri,
            'uid' => $id !== null ? 'vk:video' . $id : $uri,
            'title' => $this->decodeEntities($this->str($entry, 'name')),
            'description' => $description,
            'thumbnail' => $this->str($entry, 'thumbnailUrl'),
            'timestamp' => $timestamp !== false && $timestamp > 0 ? $timestamp : null,
            'author' => $this->htmlAuthor($entry),
            'duration' => $this->parseIsoDuration($this->str($entry, 'duration')),
            'views' => $this->extractViewCount($entry),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extractVideoGallery(\Dom\HTMLDocument $dom): ?array
    {
        foreach ($dom->querySelectorAll('script[type="application/ld+json"]') as $script) {
            $json = trim($script->textContent ?? '');
            if ($json === '') {
                continue;
            }

            try {
                $data = Json::decode($json);
            } catch (\JsonException) {
                continue;
            }

            if (is_array($data) === false || ($data['@type'] ?? null) !== 'VideoGallery') {
                continue;
            }

            if ($this->filterArrays($data['video'] ?? []) !== []) {
                return $data;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function videoHrefs(\Dom\HTMLDocument $dom): array
    {
        $hrefs = [];
        foreach ($dom->querySelectorAll('a[data-video-thumb="true"]') as $link) {
            $href = trim($link->getAttribute('href') ?? '');
            if ($href !== '' && in_array($href, $hrefs, true) === false) {
                $hrefs[] = $href;
            }
        }

        return $hrefs;
    }

    private function videoId(string $url): ?string
    {
        return preg_match('#/video(-?\d+_\d+)#', $url, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * @param array{uri: string, uid: string, title: string, description: string, thumbnail: string, timestamp: int|null, author: string, duration: int|null, views: int|null} $video
     * @return array<string, mixed>
     */
    private function renderItem(array $video, bool $skipDescription): array
    {
        $title = strip_invisible_unicode($video['title']);
        $title = $title !== '' ? $title : 'Untitled';

        $categories = $this->extractHashtags($video['description']);
        $description = $this->removeHashtags($video['description']);

        $content = '';
        if ($video['thumbnail'] !== '') {
            $content .= sprintf(
                '<p><a href="%s"><img src="%s" style="max-width: %dpx; width: auto;"></a></p>',
                e($video['uri']),
                e($video['thumbnail']),
                self::MAX_IMAGE_WIDTH
            );
        }

        $stats = [];
        if ($video['duration'] !== null) {
            $stats[] = 'Duration: ' . $this->formatDuration($video['duration']);
        }
        if ($video['views'] !== null) {
            $stats[] = 'Views: ' . number_format($video['views'], 0, '.', ' ');
        }
        if ($stats !== []) {
            $content .= '<p>' . e(implode(' | ', $stats)) . '</p>';
        }

        if ($skipDescription === false && $description !== '') {
            $content .= '<p>' . $this->formatDescription($description) . '</p>';
        }

        $item = [
            'uri' => $video['uri'],
            'title' => $title,
            'content' => $content !== '' ? $content : e($title),
            'uid' => $video['uid'],
        ];

        if ($video['author'] !== '') {
            $item['author'] = strip_invisible_unicode($video['author']);
        }

        if ($categories !== []) {
            $item['categories'] = $categories;
        }

        if ($video['timestamp'] !== null) {
            $item['timestamp'] = $video['timestamp'];
        }

        return $item;
    }

    private function formatDescription(string $text): string
    {
        $parts = preg_split('#(https?://[^\s<>"\']+)#iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return nl2br(e($text), false);
        }

        $result = '';
        foreach ($parts as $part) {
            if (preg_match('#^https?://#i', $part) === 1) {
                $result .= '<a href="' . e($part) . '">' . e($part) . '</a>';
            } else {
                $result .= nl2br(e($part), false);
            }
        }

        return $result;
    }

    /**
     * Converts an ISO 8601 duration like PT1H17M47S into seconds.
     */
    private function parseIsoDuration(string $duration): ?int
    {
        if ($duration === '' || $duration === 'PT') {
            return null;
        }

        if (preg_match('#^PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$#', $duration, $matches) !== 1) {
            return null;
        }

        $hours = (int) ($matches[1] ?? '');
        $minutes = (int) ($matches[2] ?? '');
        $seconds = (int) ($matches[3] ?? '');

        return $hours * 3600 + $minutes * 60 + $seconds;
    }

    private function formatDuration(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $rest = $seconds % 60;

        return $hours > 0 ? sprintf('%d:%02d:%02d', $hours, $minutes, $rest) : sprintf('%d:%02d', $minutes, $rest);
    }

    /**
     * @param array<string, mixed> $video
     */
    private function extractViewCount(array $video): ?int
    {
        $statistics = $video['interactionStatistic'] ?? null;
        if (is_array($statistics) === false) {
            return null;
        }

        if (isset($statistics['@type']) === true) {
            $statistics = [$statistics];
        }

        foreach ($statistics as $statistic) {
            if (is_array($statistic) === false) {
                continue;
            }

            $type = $statistic['interactionType'] ?? null;
            if (is_string($type) === false || str_ends_with($type, 'WatchAction') === false) {
                continue;
            }

            $count = $statistic['userInteractionCount'] ?? null;
            if (is_int($count) === true) {
                return $count;
            }
            if (is_string($count) === true && is_numeric($count) === true) {
                return (int) $count;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function htmlAuthor(array $entry): string
    {
        $author = $entry['author'] ?? null;
        if (is_array($author) === false) {
            return '';
        }

        $name = $author['name'] ?? null;

        return is_string($name) === true ? $this->decodeEntities(trim($name)) : '';
    }

    private function decodeEntities(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @return list<string>
     */
    private function extractHashtags(string $text): array
    {
        if (preg_match_all('/#([\p{L}\p{N}_]+)/u', $text, $matches) === 0) {
            return [];
        }

        return array_values(array_unique($matches[1]));
    }

    private function removeHashtags(string $text): string
    {
        return trim(preg_replace('/\s*#[\p{L}\p{N}_]+/u', '', $text) ?? $text);
    }

    /**
     * @param array<array-key, mixed> $images
     */
    private function largestImage(array $images): string
    {
        $best = '';
        $bestWidth = 0;

        foreach ($images as $image) {
            if (is_array($image) === false) {
                continue;
            }

            $url = $image['url'] ?? null;
            $width = $image['width'] ?? null;
            if (is_string($url) === true && $url !== '' && is_int($width) === true && $width > $bestWidth) {
                $bestWidth = $width;
                $best = $url;
            }
        }

        return $best;
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function splitPlaylistId(string $input): ?array
    {
        return preg_match('/^(-?\d+)_(-?\d+)$/', $input, $matches) === 1 ? [(int) $matches[1], (int) $matches[2]] : null;
    }

    private function targetKey(): string
    {
        $channel = trim((string) $this->getInput('u'));

        return md5($channel !== '' ? 'channel:' . $channel : 'playlist:' . trim((string) $this->getInput('p')));
    }

    private function extractChannelHandle(string $input): string
    {
        if (preg_match(self::CHANNEL_REGEX, $input, $matches) === 1) {
            return $matches[1];
        }

        $input = trim($input);

        return str_starts_with($input, '@') === true ? $input : '@' . $input;
    }

    private function extractPlaylistId(string $input): string
    {
        if (preg_match(self::PLAYLIST_REGEX, $input, $matches) === 1) {
            return $matches[1];
        }

        return trim($input);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function str(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) === true ? trim($value) : '';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function nonNegativeInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_int($value) === true && $value >= 0 ? $value : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filterArrays(mixed $value): array
    {
        if (is_array($value) === false) {
            return [];
        }

        return array_values(array_filter($value, static fn(mixed $item): bool => is_array($item) === true));
    }
}
