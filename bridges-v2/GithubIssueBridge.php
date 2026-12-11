<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\GithubClient;

use function break_annoying_html_tags;
use function e;

final class GithubIssueBridge extends BridgeAbstract
{
    public const NAME = 'GitHub Issues';
    public const URI = 'https://github.com/';
    public const DESCRIPTION = 'Returns the issues of a GitHub project';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 600;

    public const PARAMETERS = [
        [
            'owner' => [
                'name' => 'Owner',
                'exampleValue' => 'RSS-Bridge',
                'required' => true,
            ],
            'repo' => [
                'name' => 'Repository',
                'exampleValue' => 'rss-bridge',
                'required' => true,
            ],
            'q' => [
                'name' => 'Search Query',
                'defaultValue' => 'is:issue is:open sort:updated-desc',
                'required' => true,
            ],
            'e' => [
                'name' => 'Show Events',
                'type' => 'checkbox',
            ],
            'limit' => [
                'name' => 'Posts limit',
                'type' => 'number',
                'defaultValue' => 10,
            ],
        ],
    ];

    private const string SEARCH_TYPE_QUALIFIER = 'is:issue';

    public function getName(): string
    {
        $owner = (string) $this->getInput('owner');
        $repo = (string) $this->getInput('repo');

        if ($owner !== '' && $repo !== '') {
            return self::NAME . ' for ' . $owner . '/' . $repo;
        }

        return parent::getName();
    }

    public function getURI(): string
    {
        $owner = (string) $this->getInput('owner');
        $repo = (string) $this->getInput('repo');

        if ($owner !== '' && $repo !== '') {
            return self::URI . rawurlencode($owner) . '/' . rawurlencode($repo) . '/issues';
        }

        return parent::getURI();
    }

    public function collectData(): void
    {
        $parsed = $this->parseSearchQuery((string) $this->getInput('q'));
        $owner = (string) $this->getInput('owner');
        $repo = (string) $this->getInput('repo');
        $limit = max(1, (int) ($this->getInput('limit') ?? 10));

        $repoQualifier = 'repo:' . $owner . '/' . $repo;
        $q = trim($parsed['q'] . ' ' . self::SEARCH_TYPE_QUALIFIER . ' ' . $repoQualifier);

        $params = [
            'q' => $q,
            'per_page' => min(50, $limit),
        ];

        if ($parsed['sort'] !== null) {
            $params['sort'] = $parsed['sort'];
        }
        if ($parsed['order'] !== null) {
            $params['order'] = $parsed['order'];
        }

        $cache = $this->cache;
        $logger = $this->logger;
        if ($cache === null || $logger === null) {
            throwServerException('GitHub bridge requires cache and logger services.');
        }

        $client = new GithubClient($cache, $logger);

        try {
            $result = $client->searchIssues($params);
        } catch (\HttpException $e) {
            throw $e;
        } catch (\Exception $e) {
            throwServerException('GitHub API error: ' . $e->getMessage());
        }

        $count = 0;
        foreach ($result['items'] as $issue) {
            if ($count >= $limit) {
                break;
            }

            $this->items[] = $this->buildIssueItem($issue, $owner, $repo);
            $count++;
        }
    }

    /**
     * @param array<string, mixed> $issue
     * @return array{uri: string, title: string, author: string, timestamp: int, content: string, uid: string}
     */
    private function buildIssueItem(array $issue, string $owner, string $repo): array
    {
        $labels = [];
        $rawLabels = $issue['labels'] ?? null;
        if (is_array($rawLabels) === true) {
            foreach ($rawLabels as $label) {
                $name = is_array($label) === true ? ($label['name'] ?? null) : $label;
                if (is_string($name) === true && $name !== '') {
                    $labels[] = $name;
                }
            }
        }

        $content = GithubClient::renderGitHubMarkdown((string) ($issue['body'] ?? ''), $owner, $repo);

        if ($labels !== []) {
            $content = '<p><strong>Labels:</strong> ' . e(implode(', ', $labels)) . '</p>' . $content;
        }

        $content = break_annoying_html_tags($content);

        $createdAt = $issue['created_at'] ?? null;
        $timestamp = is_string($createdAt) === true ? strtotime($createdAt) : false;

        $user = $issue['user'] ?? null;
        $author = is_array($user) === true && isset($user['login']) === true && is_string($user['login']) === true ? $user['login'] : '';

        return [
            'uri' => (string) ($issue['html_url'] ?? ''),
            'title' => (string) ($issue['title'] ?? ''),
            'author' => $author,
            'timestamp' => $timestamp !== false ? $timestamp : time(),
            'content' => $content,
            'uid' => (string) ($issue['id'] ?? ''),
        ];
    }

    /**
     * @return array{q: string, sort: ?string, order: ?string}
     */
    private function parseSearchQuery(string $query): array
    {
        $sort = null;
        $order = null;

        $count = preg_match_all('/\bsort:([a-zA-Z\-]+)\b/', $query, $matches);
        if ($count !== false && $count > 0) {
            $value = $matches[1][$count - 1];
            if (str_ends_with($value, '-desc') === true) {
                $sort = substr($value, 0, -5);
                $order = 'desc';
            } elseif (str_ends_with($value, '-asc') === true) {
                $sort = substr($value, 0, -4);
                $order = 'asc';
            } else {
                $sort = $value;
            }
        }

        $stripped = preg_replace('/\bsort:[a-zA-Z\-]+\b/', '', $query);
        $query = is_string($stripped) === true ? $stripped : $query;
        $collapsed = preg_replace('/\s+/', ' ', $query);

        return [
            'q' => trim(is_string($collapsed) === true ? $collapsed : $query),
            'sort' => $sort,
            'order' => $order,
        ];
    }
}
