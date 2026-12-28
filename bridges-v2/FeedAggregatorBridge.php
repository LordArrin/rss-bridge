<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\LocalHost;
use RSSBridge\Utils\Json;

use function raw;

final class FeedAggregatorBridge extends BridgeAbstract
{
    public const NAME = 'Feed Aggregator';
    public const URI = 'https://github.com/LordArrin/rss-bridge';
    public const DESCRIPTION = 'Combines multiple local RSS-Bridge feeds into a single sorted feed. Only accepts URLs from the configured DOMAIN';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 1800;

    private const int FEED_COUNT = 5;
    private const int DEFAULT_LIMIT = 50;

    public const PARAMETERS = [
        '' => [
            'feed_1' => [
                'name' => 'Feed URL #1',
                'type' => 'text',
                'required' => true,
            ],
            'feed_2' => [
                'name' => 'Feed URL #2',
                'type' => 'text',
                'required' => false,
            ],
            'feed_3' => [
                'name' => 'Feed URL #3',
                'type' => 'text',
                'required' => false,
            ],
            'feed_4' => [
                'name' => 'Feed URL #4',
                'type' => 'text',
                'required' => false,
            ],
            'feed_5' => [
                'name' => 'Feed URL #5',
                'type' => 'text',
                'required' => false,
            ],
            'limit' => self::LIMIT,
        ],
    ];

    public function collectData(): void
    {
        $urls = [];
        for ($i = 1; $i <= self::FEED_COUNT; $i++) {
            $url = (string) $this->getInput('feed_' . $i);
            if ($url !== '') {
                $urls[] = $url;
            }
        }

        if ($urls === []) {
            throwClientException('At least one feed URL is required');
        }

        $limitInput = (int) $this->getInput('limit');
        $limit = $limitInput > 0 ? $limitInput : self::DEFAULT_LIMIT;

        $allItems = [];

        foreach ($urls as $url) {
            $this->assertLocalFeedUrl($url);

            $jsonUrl = $this->normalizeFeedUrl($url, 'Json');

            try {
                $body = LocalHost::getContents($jsonUrl);
                if ($body === '') {
                    continue;
                }

                $data = Json::decode($body);
                if (is_array($data) === false) {
                    continue;
                }

                $items = $data['items'] ?? $data['entries'] ?? [];
                if (is_array($items) === false) {
                    continue;
                }

                foreach ($items as $item) {
                    if (is_array($item) === false) {
                        continue;
                    }

                    $allItems[] = $this->buildItem($item, $jsonUrl);
                }
            } catch (\JsonException) {
                $this->logger?->warning(sprintf('FeedAggregator: JSON parse error for %s', $jsonUrl));
            } catch (\Exception) {
                $this->logger?->warning(sprintf('FeedAggregator: failed to fetch %s', $jsonUrl));
            }
        }

        usort($allItems, static fn(array $a, array $b): int => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));

        $this->items = array_slice($allItems, 0, $limit);
    }

    private function assertLocalFeedUrl(string $url): void
    {
        try {
            LocalHost::assertLocalUrl($url);
        } catch (\ClientException) {
            throwClientException('Invalid feed URL: only local RSS-Bridge display URLs from the configured domain are allowed.');
        }
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function buildItem(array $item, string $jsonUrl): array
    {
        $rawTitle = $item['title'] ?? null;
        $title = is_string($rawTitle) === true && $rawTitle !== '' ? $rawTitle : 'Aggregated Item';

        $rawUri = $item['uri'] ?? $item['url'] ?? '';
        $uri = is_string($rawUri) === true ? $rawUri : '';

        $rawContent = $item['content'] ?? $item['content_html'] ?? '';
        $content = is_string($rawContent) === true ? $rawContent : '';
        if ($content !== '') {
            $content = raw($content);
        }

        $author = $this->extractAuthor($item);
        $timestamp = $this->extractTimestamp($item);

        $originalId = $uri !== '' ? $uri : $title . '|' . $content;

        return [
            'title' => $title,
            'uri' => $uri,
            'author' => $author !== '' ? $author : null,
            'timestamp' => $timestamp,
            'content' => $content,
            'uid' => $jsonUrl . '|' . $originalId,
        ];
    }

    /**
     * @param array<string, mixed> $item
     */
    private function extractAuthor(array $item): string
    {
        $author = $item['author'] ?? null;
        if (is_string($author) === true && trim($author) !== '') {
            return trim($author);
        }

        if (is_array($author) === true && isset($author['name']) === true && is_string($author['name']) === true) {
            return trim($author['name']);
        }

        $authors = $item['authors'] ?? null;
        if (is_array($authors) === true) {
            $names = array_column($authors, 'name');

            return implode(', ', array_filter($names, static fn(mixed $name): bool => is_string($name) === true && $name !== ''));
        }

        return '';
    }

    /**
     * @param array<string, mixed> $item
     */
    private function extractTimestamp(array $item): ?int
    {
        $timestamp = $item['timestamp'] ?? null;
        if (is_int($timestamp) === true) {
            return $timestamp;
        }

        if (is_string($timestamp) === true && is_numeric($timestamp) === true) {
            return (int) $timestamp;
        }

        foreach (['date_modified', 'date_published'] as $key) {
            $date = $item[$key] ?? null;
            if (is_string($date) === true && $date !== '') {
                $parsed = strtotime($date);
                if ($parsed !== false) {
                    return $parsed;
                }
            }
        }

        return null;
    }

    private function normalizeFeedUrl(string $url, string $targetFormat): string
    {
        $parts = explode('?', $url, 2);
        $baseUrl = $parts[0];
        $queryString = $parts[1] ?? '';

        parse_str($queryString, $params);
        unset($params['format']);
        $params['format'] = $targetFormat;

        return $baseUrl . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
