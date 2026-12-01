<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function e;
use function extract_spa_json_raw;
use function read_json_path;

final class RutubeBridge extends BridgeAbstract
{
    public const NAME = 'Rutube';
    public const URI = 'https://rutube.ru';
    public const DESCRIPTION = 'Returns the newest videos by channel/playlist/search';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        'By channel' => [
            'c' => [
                'name' => 'Channel ID',
                'exampleValue' => 32869212,
                'type' => 'number',
                'required' => true,
            ],
            'hide_description' => [
                'name' => 'Hide video description',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Do not include video description in the feed content',
            ],
        ],
        'By playlist' => [
            'p' => [
                'name' => 'Playlist ID',
                'exampleValue' => 1413624,
                'type' => 'number',
                'required' => true,
            ],
            'hide_description' => [
                'name' => 'Hide video description',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Do not include video description in the feed content',
            ],
        ],
        'From search' => [
            's' => [
                'name' => 'Search query',
                'exampleValue' => 'Spider Man',
                'required' => true,
            ],
            'hide_description' => [
                'name' => 'Hide video description',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Do not include video description in the feed content',
            ],
        ],
    ];

    private const string LINK_REGEX = '$(https?://[a-z0-9_./?=&#-]+)(?![^<>]*>)$i';

    private const array CSS = [
        'image' => 'display:block; float:none; clear:both; max-width:600px; height:auto; margin:20px 0;',
        'link' => 'display:block; float:none; clear:both;',
    ];

    private ?string $title = null;

    public function getURI(): string
    {
        $c = $this->getInput('c');
        $p = $this->getInput('p');
        $s = $this->getInput('s');

        if ($c !== null) {
            return self::URI . '/channel/' . (string) $c . '/videos/';
        }

        if ($p !== null) {
            return self::URI . '/plst/' . (string) $p . '/';
        }

        if ($s !== null && $s !== '') {
            return self::URI . '/search/?suggest=1&query=' . rawurlencode((string) $s);
        }

        return parent::getURI();
    }

    public function getName(): string
    {
        if ($this->title !== null && $this->title !== '') {
            return $this->title . ' - ' . parent::getName();
        }

        return parent::getName();
    }

    public function collectData(): void
    {
        $c = $this->getInput('c');
        $p = $this->getInput('p');
        $s = $this->getInput('s');

        if ($c !== null) {
            $videos = $this->getVideosFromReduxState((int) $c);
        } elseif ($p !== null) {
            $videos = $this->getVideosFromPlaylistApi((int) $p);
        } elseif ($s !== null && $s !== '') {
            $videos = $this->getVideosFromSearchAPI((string) $s);
        } else {
            throwClientException('Specify a channel ID, playlist ID or search query.');
        }

        $hideDescription = (bool) $this->getInput('hide_description');

        foreach ($videos as $video) {
            if (is_object($video) === false) {
                continue;
            }

            $videoTitle = self::str($video->title ?? null);
            $videoUrl = self::str($video->video_url ?? null);

            if ($videoTitle === '' || $videoUrl === '') {
                continue;
            }

            $item = [
                'title' => $videoTitle,
                'uri' => $videoUrl,
                'content' => $this->buildItemContent($videoUrl, self::str($video->thumbnail_url ?? null), self::str($video->description ?? null), $hideDescription),
            ];

            $authorName = self::str($video->author->name ?? null);
            if ($authorName !== '') {
                $item['author'] = $authorName;
            }

            $timestamp = $this->parseTimestamp($video->publication_ts ?? null);
            if ($timestamp !== null) {
                $item['timestamp'] = $timestamp;
            }

            $this->items[] = $item;
        }

        if ($this->items === []) {
            if ($this->queriedContext === 'From search') {
                throwClientException('No videos found for this search query.');
            }

            throwServerException('No videos found. The source layout may have changed.');
        }
    }

    /**
     * @return list<mixed>
     */
    private function getVideosFromReduxState(int $channelId): array
    {
        $reduxState = $this->getReduxState(getContents($this->getURI()));

        $videos = $this->queryResults($reduxState, 'allVideos(' . $channelId . ',)');
        if ($videos === []) {
            $videos = $this->queryResults($reduxState, 'videos(' . $channelId . ',)');
        }

        $name = read_json_path($reduxState, 'api', 'queries', 'channelInfo({"userChannelId":' . $channelId . '})', 'data', 'name');
        if (is_string($name) === true && $name !== '') {
            $this->title = $name;
        }

        return $videos;
    }

    private function getReduxState(string $html): object
    {
        $raw = extract_spa_json_raw($html, 'reduxState');
        if ($raw === null) {
            throwServerException('Could not find reduxState');
        }

        try {
            $decoded = Json::decode($this->unescapeHex($raw), false);
        } catch (\JsonException $e) {
            throwServerException('Failed to decode reduxState JSON: ' . $e->getMessage());
        }

        if (is_object($decoded) === false) {
            throwServerException('Unexpected reduxState structure');
        }

        return $decoded;
    }

    private function unescapeHex(string $json): string
    {
        $result = preg_replace_callback('/\\\\x([0-9a-fA-F]{2})/', static function (array $matches): string {
            $code = (int) hexdec($matches[1]);

            if ($code < 0 || $code > 255) {
                return $matches[0];
            }

            $char = chr($code);

            if ($char === '"' || $char === '\\') {
                return '\\' . $char;
            }

            if ($code < 0x20) {
                return sprintf('\\u%04x', $code);
            }

            return $char;
        }, $json);

        return is_string($result) === true ? $result : $json;
    }

    /**
     * @return list<mixed>
     */
    private function queryResults(object $reduxState, string $queryKey): array
    {
        $results = read_json_path($reduxState, 'api', 'queries', $queryKey, 'data', 'results');

        if (is_array($results) === true) {
            return array_values($results);
        }

        if (is_object($results) === true) {
            return array_values((array) $results);
        }

        return [];
    }

    /**
     * @return list<mixed>
     */
    private function getVideosFromPlaylistApi(int $playlistId): array
    {
        $meta = $this->fetchJson(self::URI . '/api/playlist/custom/' . $playlistId . '/?client=wdp');
        $title = is_object($meta) === true ? self::str($meta->title ?? null) : '';
        if ($title !== '') {
            $this->title = $title;
        }

        $data = $this->fetchJson(self::URI . '/api/playlist/custom/' . $playlistId . '/videos/?client=wdp&page=1');

        return $this->apiResults($data);
    }

    /**
     * @return list<mixed>
     */
    private function getVideosFromSearchAPI(string $query): array
    {
        $this->title = 'Поиск ' . $query;

        $data = $this->fetchJson(self::URI . '/api/search/video/?suggest=1&client=wdp&query=' . rawurlencode($query));

        return $this->apiResults($data);
    }

    private function fetchJson(string $url): mixed
    {
        try {
            return Json::decode(getContents($url), false);
        } catch (\JsonException $e) {
            throwServerException('Invalid JSON response from API: ' . $e->getMessage());
        }
    }

    /**
     * @return list<mixed>
     */
    private function apiResults(mixed $data): array
    {
        if (is_object($data) === false || isset($data->results) === false || is_array($data->results) === false) {
            throwServerException('Unexpected response structure from API');
        }

        return array_values($data->results);
    }

    private function parseTimestamp(mixed $value): ?int
    {
        if (is_int($value) === true) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) === true && $value !== '') {
            if (is_numeric($value) === true) {
                $numeric = (int) $value;

                return $numeric > 0 ? $numeric : null;
            }

            $timestamp = strtotime($value);

            return $timestamp !== false && $timestamp > 0 ? $timestamp : null;
        }

        return null;
    }

    private function buildItemContent(string $videoUrl, string $thumbnailUrl, string $description, bool $hideDescription): string
    {
        $content = '';

        if ($thumbnailUrl !== '') {
            $content .= '<a href="' . e($videoUrl) . '" style="' . self::CSS['link'] . '">';
            $content .= '<img src="' . e($thumbnailUrl) . '" alt="" style="' . self::CSS['image'] . '" loading="lazy">';
            $content .= '</a><br>';
        }

        if ($hideDescription === false && $description !== '') {
            $content .= $this->renderDescription($description);
        }

        return $content;
    }

    private function renderDescription(string $description): string
    {
        $parts = preg_split(self::LINK_REGEX, $description, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return nl2br(e($description));
        }

        $html = '';
        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                $html .= '<a href="' . e($part) . '" rel="noopener">' . e($part) . '</a>';
            } else {
                $html .= e($part);
            }
        }

        return nl2br($html);
    }

    private static function str(mixed $value): string
    {
        return is_string($value) === true ? $value : '';
    }
}
