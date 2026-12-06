<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;
use RSSBridge\Utils\Url;

use function e;
use function matches_keyword_rules;

final class DockerHubBridge extends BridgeAbstract
{
    public const NAME = 'Docker Hub';
    public const URI = 'https://hub.docker.com';
    public const DESCRIPTION = 'Returns new images for a container';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        'User Submitted Image' => [
            'user' => [
                'name' => 'User',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'lordarrin',
            ],
            'repo' => [
                'name' => 'Repository',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'rss-bridge',
            ],
        ],
        'Official Image' => [
            'repo' => [
                'name' => 'Repository',
                'type' => 'text',
                'required' => true,
                'exampleValue' => 'postgres',
            ],
        ],
        'global' => [
            'filter' => [
                'name' => 'Filter tags',
                'type' => 'text',
                'required' => false,
                'exampleValue' => '15.*-alpine*, -rc*',
                'title' => 'Comma = OR, + = AND, * = wildcard, leading - = exclude, \ escapes. Plain text matches as a substring and is applied server-side. Wildcard rules scan the 300 newest tags. Empty = all tags',
            ],
            'limit' => [
                'name' => 'Limit',
                'type' => 'number',
                'defaultValue' => self::DEFAULT_LIMIT,
                'title' => 'Maximum number of tags to return (max 100)',
            ],
        ],
    ];

    private const string API_URL = 'https://hub.docker.com/v2/repositories/';
    private const string IMAGE_URL_REGEX = '/hub\.docker\.com\/r\/([\w]+)\/([\w-]+)\/?/';
    private const string OFFICIAL_IMAGE_URL_REGEX = '/hub\.docker\.com\/_\/([\w-]+)\/?/';

    private const int PAGE_SIZE = 100;
    private const int DEFAULT_LIMIT = 25;
    private const int MAX_LIMIT = 100;
    private const int FILTER_PAGES = 3;

    private const array FILTER_METACHARS = ['*', '+', ',', '\\'];

    private const array CSS = [
        'table' => 'width: 400px; border-collapse: collapse; margin: 10px 0;',
        'header' => 'text-align: left; border: 2px solid #ccc; padding: 6px 10px;',
        'cell' => 'border: 1px solid #ccc; padding: 6px 10px;',
    ];

    /**
     * @return array<string, mixed>|null
     */
    public function detectParameters(string $url): ?array
    {
        if (preg_match(self::IMAGE_URL_REGEX, $url, $matches) === 1) {
            return [
                'context' => 'User Submitted Image',
                'user' => $matches[1],
                'repo' => $matches[2],
            ];
        }

        if (preg_match(self::OFFICIAL_IMAGE_URL_REGEX, $url, $matches) === 1) {
            return [
                'context' => 'Official Image',
                'repo' => $matches[1],
            ];
        }

        return null;
    }

    public function collectData(): void
    {
        $limit = max(1, min(self::MAX_LIMIT, (int) ($this->getInput('limit') ?? self::DEFAULT_LIMIT)));
        $filter = trim((string) $this->getInput('filter'));
        $serverFilter = $this->serverFilter($filter);
        $pages = $filter !== '' ? self::FILTER_PAGES : 1;

        $records = [];

        for ($page = 1; $page <= $pages; $page++) {
            $results = $this->fetchPage($page, $serverFilter);
            if (is_array($results) === false || $results === []) {
                break;
            }

            foreach ($results as $result) {
                if (is_object($result) === false) {
                    continue;
                }

                $name = (string) ($result->name ?? '');
                if ($name === '') {
                    continue;
                }
                if ($filter !== '' && matches_keyword_rules($name, $filter) === false) {
                    continue;
                }

                $id = (string) ($result->id ?? '');
                $author = isset($result->last_updater_username) === true ? (string) $result->last_updater_username : null;

                $timestamp = 0;
                $lastPushed = '';
                if (isset($result->tag_last_pushed) === true) {
                    $parsedTime = strtotime((string) $result->tag_last_pushed);
                    if ($parsedTime !== false) {
                        $timestamp = $parsedTime;
                        $lastPushed = gmdate('Y-m-d H:i:s', $parsedTime) . ' UTC';
                    }
                }

                $records[] = [
                    'name' => $name,
                    'uid' => $id !== '' ? $id : $this->getRepo() . ':' . $name,
                    'author' => $author,
                    'pushed' => $lastPushed,
                    'timestamp' => $timestamp,
                    'images' => $this->getImagesTable($result),
                ];

                if (count($records) >= $limit) {
                    break 2;
                }
            }

            if (count($results) < self::PAGE_SIZE) {
                break;
            }
        }

        usort($records, static fn($a, $b): int => $b['timestamp'] <=> $a['timestamp']);

        foreach ($records as $record) {
            $item = [
                'title' => $record['name'],
                'uid' => $record['uid'],
                'uri' => $this->getTagUrl($record['name']),
                'author' => $record['author'],
                'content' => $this->buildItemContent($record['name'], $record['pushed'], $record['images']),
            ];

            if ($record['timestamp'] > 0) {
                $item['timestamp'] = $record['timestamp'];
            }

            $this->items[] = $item;
        }
    }

    public function getURI(): string
    {
        $uri = $this->getWebUrl();
        $serverFilter = $this->serverFilter(trim((string) $this->getInput('filter')));

        if ($serverFilter !== '') {
            $uri .= '/tags?page=1&name=' . rawurlencode($serverFilter);
        }

        return $uri;
    }

    public function getName(): string
    {
        if ((string) $this->getInput('repo') === '') {
            return parent::getName();
        }

        $name = $this->getRepo();
        $filter = trim((string) $this->getInput('filter'));

        if ($filter !== '') {
            $name .= ' [' . $filter . ']';
        }

        return $name . ' - Docker Hub';
    }

    private function serverFilter(string $filter): string
    {
        if ($filter === '' || str_starts_with($filter, '-') === true) {
            return '';
        }

        foreach (self::FILTER_METACHARS as $meta) {
            if (str_contains($filter, $meta) === true) {
                return '';
            }
        }

        return $filter;
    }

    private function fetchPage(int $page, string $serverFilter): mixed
    {
        $url = sprintf('%s%s/tags/?page_size=%d&page=%d', self::API_URL, $this->getNamespace(), self::PAGE_SIZE, $page);

        if ($serverFilter !== '') {
            $url .= '&name=' . rawurlencode($serverFilter);
        }

        try {
            $data = Json::decode(getContents($url), false);
        } catch (\JsonException $e) {
            throwServerException('Failed to decode Docker Hub API response: ' . $e->getMessage());
        }

        if (is_object($data) === false || isset($data->results) === false || is_array($data->results) === false) {
            throwServerException('Unexpected Docker Hub API response: no tag list returned.');
        }

        return $data->results;
    }

    private function buildItemContent(string $tagName, string $lastPushed, string $imagesHtml): string
    {
        return sprintf(
            '<strong>Tag</strong><br><p>%s</p><strong>Last pushed</strong><br><p>%s</p><strong>Images</strong><br>%s',
            e($tagName),
            e($lastPushed),
            $imagesHtml
        );
    }

    private function getRepo(): string
    {
        if ($this->queriedContext === 'Official Image') {
            return (string) $this->getInput('repo');
        }

        return (string) $this->getInput('user') . '/' . (string) $this->getInput('repo');
    }

    private function getNamespace(): string
    {
        if ($this->queriedContext === 'Official Image') {
            return sprintf('library/%s', (string) $this->getInput('repo'));
        }

        if ($this->queriedContext === 'User Submitted Image') {
            return $this->getRepo();
        }

        throwClientException('Invalid context');
    }

    private function getWebUrl(): string
    {
        if ($this->queriedContext === 'Official Image') {
            return sprintf('%s/_/%s', self::URI, (string) $this->getInput('repo'));
        }

        if ($this->queriedContext === 'User Submitted Image') {
            return sprintf('%s/r/%s', self::URI, $this->getRepo());
        }

        return parent::getURI();
    }

    private function getLayerUrl(string $name, string $digest): string
    {
        return sprintf(
            '%s/layers/%s/%s/images/%s',
            self::URI,
            $this->getNamespace(),
            rawurlencode($name),
            rawurlencode(str_replace(':', '-', $digest))
        );
    }

    private function getTagUrl(string $name): string
    {
        return sprintf('%s/tags?name=%s', $this->getWebUrl(), rawurlencode($name));
    }

    private function getImagesTable(object $result): string
    {
        $images = $result->images ?? null;
        if (is_array($images) === false) {
            return '<p>No images available</p>';
        }

        $name = (string) ($result->name ?? '');
        $rows = [];

        foreach ($images as $image) {
            if (is_object($image) === false) {
                continue;
            }

            $os = (string) ($image->os ?? '');
            $architecture = (string) ($image->architecture ?? '');

            if ($os === 'unknown' && $architecture === 'unknown') {
                continue;
            }

            $digest = (string) ($image->digest ?? '');
            $variant = (string) ($image->variant ?? '');
            $size = (int) ($image->size ?? 0);

            $platform = $architecture . ($variant !== '' ? '/' . $variant : '');
            if ($os !== '') {
                $platform = $os . '/' . $platform;
            }

            $rows[$platform . '|' . $digest] = sprintf(
                '<tr><td style="%s"><a href="%s">%s</a></td><td style="%s">%s</td><td style="%s">%s</td></tr>',
                self::CSS['cell'],
                e($this->getLayerUrl($name, $digest)),
                e($this->getShortDigestId($digest)),
                self::CSS['cell'],
                e($platform),
                self::CSS['cell'],
                e(Url::formatBytes($size))
            );
        }

        if ($rows === []) {
            return '<p>No images available</p>';
        }

        ksort($rows);

        return sprintf(
            '<table style="%s"><thead><tr><th style="%s">Digest</th><th style="%s">OS/architecture</th><th style="%s">Compressed Size</th></tr></thead><tbody>%s</tbody></table>',
            self::CSS['table'],
            self::CSS['header'],
            self::CSS['header'],
            self::CSS['header'],
            implode('', $rows)
        );
    }

    private function getShortDigestId(string $digest): string
    {
        $parts = explode(':', $digest);
        if (count($parts) < 2) {
            return $digest;
        }
        return substr($parts[1], 0, 12);
    }
}
