<?php

declare(strict_types=1);

namespace RSSBridge;

use RSSBridge\Utils\Json;
use RSSBridge\Caches\CacheInterface;
use RSSBridge\Configuration;
use RSSBridge\Http\Response;
use RSSBridge\Logger\Logger;

/**
 * GitHub API client with built-in rate limit handling.
 *
 * @see https://docs.github.com/en/rest
 * @see https://docs.github.com/en/graphql
 */
final class GithubClient
{
    public const string BASE = 'https://api.github.com';
    public const string URI = 'https://github.com';

    private const int DISCUSSION_COMMENT_PAGES = 5;

    private CacheInterface $cache;
    private Logger $logger;
    private ?string $token;

    public function __construct(CacheInterface $cache, Logger $logger)
    {
        $this->cache = $cache;
        $this->logger = $logger;

        $globalToken = Configuration::getConfig('GitHub', 'token');
        $this->token = is_string($globalToken) === true && $globalToken !== '' ? $globalToken : null;
    }

    public static function create(?CacheInterface $cache, ?Logger $logger): self
    {
        if ($cache === null || $logger === null) {
            throw new \ServerException('GitHub bridge requires cache and logger services.');
        }
        return new self($cache, $logger);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchPullRequests(string $owner, string $repo): array
    {
        $result = $this->fetch(sprintf('/repos/%s/%s/pulls?per_page=30', $owner, $repo));
        return self::filterObjectList($result);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchPullRequestComments(string $owner, string $repo, int $id): array
    {
        return $this->fetchIssueComments($owner, $repo, $id);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchIssueComments(string $owner, string $repo, int $id): array
    {
        $comments = $this->fetch(sprintf('/repos/%s/%s/issues/%s/comments', $owner, $repo, $id));

        return array_reverse(self::filterObjectList($comments));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchReleases(string $owner, string $repo): array
    {
        $result = $this->fetch(sprintf('/repos/%s/%s/releases?per_page=100', $owner, $repo));
        return self::filterObjectList($result);
    }

    /**
     * Fetch repository events (including issue comments).
     * One request returns up to 100 recent events.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchRepositoryEvents(string $owner, string $repo): array
    {
        $result = $this->fetch(sprintf('/repos/%s/%s/events?per_page=100', $owner, $repo));
        return self::filterObjectList($result);
    }

    /**
     * Search issues across GitHub using the Search API.
     *
     * @param array<string, mixed> $params Query parameters (q, sort, order, per_page, page)
     * @return array{items: array<int, array<string, mixed>>, total_count: int}
     * @see https://docs.github.com/en/rest/search/search#search-issues-and-pull-requests
     */
    public function searchIssues(array $params): array
    {
        $url = '/search/issues?' . http_build_query($params);
        $result = $this->fetch($url);

        $items = $result['items'] ?? [];
        if (is_array($items) === false) {
            $items = [];
        }

        $totalRaw = $result['total_count'] ?? 0;
        $total = 0;
        if (is_int($totalRaw) === true) {
            $total = $totalRaw;
        } elseif (is_string($totalRaw) === true && is_numeric($totalRaw) === true) {
            $total = (int) $totalRaw;
        }

        return [
            'items' => self::filterObjectList($items),
            'total_count' => $total,
        ];
    }

    public function fetchTagCommitMessage(string $owner, string $repo, string $tagName): string
    {
        try {
            $response = $this->fetch(sprintf('/repos/%s/%s/commits/%s', $owner, $repo, rawurlencode($tagName)));
            $commit = $response['commit'] ?? null;
            if (is_array($commit) === true) {
                $message = $commit['message'] ?? '';
                return is_string($message) === true ? $message : '';
            }
            return '';
        } catch (\HttpException $e) {
            $this->logger->warning(sprintf('github: Failed to fetch commit message for tag %s: %s', $tagName, $e->getMessage()));
            return '';
        }
    }

    /**
     * List packages for an organization or user.
     * package_type "all" iterates the known ecosystems (REST requires a concrete type).
     *
     * @return list<array<string, mixed>>
     */
    public function fetchPackages(string $owner, string $packageType, bool $isOrg = true): array
    {
        $scope = $isOrg === true ? 'orgs' : 'users';

        if ($packageType === 'all') {
            $merged = [];
            foreach (['container', 'maven', 'npm', 'nuget', 'rubygems'] as $type) {
                try {
                    $merged = array_merge($merged, $this->fetchPackages($owner, $type, $isOrg));
                } catch (\Exception $e) {
                    $this->logger->info(sprintf('github: packages type %s skipped: %s', $type, $e->getMessage()));
                }
            }
            return $merged;
        }

        $path = sprintf('/%s/%s/packages?package_type=%s&per_page=100', $scope, rawurlencode($owner), rawurlencode($packageType));
        return self::filterObjectList($this->fetch($path));
    }

    /**
     * List versions of a single package (concrete package_type required).
     *
     * @return list<array<string, mixed>>
     */
    public function fetchPackageVersions(string $owner, string $packageType, string $packageName, bool $isOrg = true): array
    {
        $scope = $isOrg === true ? 'orgs' : 'users';
        $path = sprintf(
            '/%s/%s/packages/%s/%s/versions?per_page=100',
            $scope,
            rawurlencode($owner),
            rawurlencode($packageType),
            rawurlencode($packageName)
        );
        return self::filterObjectList($this->fetch($path));
    }

    /**
     * Latest discussions of a repository, newest first by creation date.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchDiscussions(string $owner, string $repo, int $limit = 30): array
    {
        $limit = max(1, min(100, $limit));
        $query = <<<'GRAPHQL'
            query ($owner: String!, $repo: String!, $limit: Int!) {
              repository(owner: $owner, name: $repo) {
                discussions(first: $limit, orderBy: {field: CREATED_AT, direction: DESC}) {
                  nodes {
                    number
                    title
                    url
                    createdAt
                    bodyHTML
                    author { login }
                    category { name }
                  }
                }
              }
            }
            GRAPHQL;

        $data = $this->graphql($query, ['owner' => $owner, 'repo' => $repo, 'limit' => $limit]);
        $repository = $data['repository'] ?? null;
        $discussions = is_array($repository) === true ? ($repository['discussions'] ?? null) : null;
        $nodes = is_array($discussions) === true ? ($discussions['nodes'] ?? []) : [];

        return self::filterObjectList(is_array($nodes) === true ? $nodes : []);
    }

    /**
     * Top-level comments of a discussion plus their replies, flattened.
     * Paginates up to DISCUSSION_COMMENT_PAGES pages of 100 comments;
     * replies are capped at 100 per comment.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchDiscussionComments(string $owner, string $repo, int $number): array
    {
        $query = <<<'GRAPHQL'
            query ($owner: String!, $repo: String!, $number: Int!, $after: String) {
              repository(owner: $owner, name: $repo) {
                discussion(number: $number) {
                  comments(first: 100, after: $after) {
                    pageInfo { hasNextPage endCursor }
                    nodes {
                      url
                      createdAt
                      bodyHTML
                      author { login }
                      replies(first: 100) {
                        nodes {
                          url
                          createdAt
                          bodyHTML
                          author { login }
                        }
                      }
                    }
                  }
                }
              }
            }
            GRAPHQL;

        $comments = [];
        $after = null;

        for ($page = 0; $page < self::DISCUSSION_COMMENT_PAGES; $page++) {
            $data = $this->graphql($query, ['owner' => $owner, 'repo' => $repo, 'number' => $number, 'after' => $after]);
            $repository = $data['repository'] ?? null;
            $discussion = is_array($repository) === true ? ($repository['discussion'] ?? null) : null;
            if ($discussion === null) {
                if ($page === 0) {
                    throw new \Exception(sprintf('Discussion %d not found in %s/%s', $number, $owner, $repo));
                }
                break;
            }
            if (is_array($discussion) === false) {
                break;
            }
            $connection = $discussion['comments'] ?? null;
            if (is_array($connection) === false) {
                break;
            }

            $nodes = $connection['nodes'] ?? [];
            foreach (self::filterObjectList(is_array($nodes) === true ? $nodes : []) as $node) {
                $replies = $node['replies'] ?? null;
                unset($node['replies']);
                $comments[] = $node;

                $replyNodes = is_array($replies) === true ? ($replies['nodes'] ?? []) : [];
                foreach (self::filterObjectList(is_array($replyNodes) === true ? $replyNodes : []) as $reply) {
                    $comments[] = $reply;
                }
            }

            $pageInfo = $connection['pageInfo'] ?? null;
            $hasNext = is_array($pageInfo) === true ? ($pageInfo['hasNextPage'] ?? false) : false;
            $cursor = is_array($pageInfo) === true ? ($pageInfo['endCursor'] ?? null) : null;
            if ($hasNext !== true || is_string($cursor) === false) {
                break;
            }
            $after = $cursor;
        }

        return $comments;
    }

    /**
     * Keeps only array entries and normalizes their keys to strings.
     * GitHub API objects always use string keys, so nothing is lost.
     *
     * @param array<mixed, mixed> $items
     * @return list<array<string, mixed>>
     */
    private static function filterObjectList(array $items): array
    {
        $result = [];

        foreach ($items as $item) {
            if (is_array($item) === false) {
                continue;
            }

            $normalized = [];
            foreach ($item as $key => $value) {
                if (is_string($key) === true) {
                    $normalized[$key] = $value;
                }
            }

            $result[] = $normalized;
        }

        return $result;
    }

    /**
     * @return array<mixed, mixed>
     */
    private function fetch(string $url): array
    {
        $cacheKey = $this->token !== null ? 'github_rate_limit_auth' : 'github_rate_limit_anon';

        if ($this->cache->get($cacheKey) === true) {
            $this->logger->info(sprintf('github: Internal rate limit (%s)', $this->token !== null ? 'authenticated' : 'anonymous'));
            throw new \RateLimitException(sprintf('Internal github rate limit (%s)', $this->token !== null ? 'authenticated' : 'anonymous'));
        }

        $this->logger->info(sprintf('github: github_client->fetch(%s)', $url));

        $headers = [
            'Accept' => 'application/vnd.github+json',
        ];
        if ($this->token !== null && $this->token !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }

        try {
            /** @var Response $response */
            $response = getContents(self::BASE . $url, $headers, [], true);

            $limit = ($response->getHeader('x-ratelimit-limit') ?? 'unknown');
            $remaining = ($response->getHeader('x-ratelimit-remaining') ?? 'unknown');
            $used = ($response->getHeader('x-ratelimit-used') ?? 'unknown');
            $reset = ($response->getHeader('x-ratelimit-reset') ?? 'unknown');

            $this->logger->info(sprintf(
                'github: limit=%s, remaining=%s, used=%s, reset=%s (%s)',
                $limit,
                $remaining,
                $used,
                $reset,
                $this->token !== null ? 'authenticated' : 'anonymous'
            ));

            if ($remaining === '0') {
                $this->logger->info(sprintf('github: REAL rate limit (0 remaining) - %s', $this->token !== null ? 'authenticated' : 'anonymous'));
                $this->cache->set($cacheKey, true, 60 * 60);
                throw new \RateLimitException(sprintf('REAL github rate limit (0 remaining) - %s', $this->token !== null ? 'authenticated' : 'anonymous'));
            }
        } catch (\HttpException $e) {
            $code = $e->getCode();

            if ($code === 401) {
                $this->logger->error('github: Authentication failed');
                throw new \Exception('Auth failed', $e->getCode(), $e);
            }

            if ($code === 404) {
                $this->logger->error('github: Resource not found');
                throw new \Exception('Repo not found', $e->getCode(), $e);
            }

            if (in_array($code, [403, 429], true) === true) {
                $remainingRaw = $e->response?->getHeader('x-ratelimit-remaining');
                $remaining = is_string($remainingRaw) === true ? $remainingRaw : null;

                // Only a primary rate limit (429, or 403 with zero quota left)
                // arms the shared backoff. A 403 with quota remaining is a
                // forbidden / missing-scope / secondary-limit response and must
                // NOT block every other GitHub bridge for an hour.
                if ($code === 429 || $remaining === '0') {
                    $this->logger->info(sprintf('github: REAL rate limit - %s', $this->token !== null ? 'authenticated' : 'anonymous'));
                    $this->cache->set($cacheKey, true, 60 * 60);
                    throw new \RateLimitException(sprintf('REAL github rate limit - %s', $this->token !== null ? 'authenticated' : 'anonymous'));
                }

                $this->logger->warning(sprintf('github: forbidden (code %d, remaining=%s), not a primary rate limit', $code, $remaining ?? 'unknown'));
                throw $e;
            }

            throw $e;
        }

        $decoded = Json::decode($response->getBody());
        if (is_array($decoded) === false) {
            throw new \Exception('Invalid JSON response from GitHub API');
        }
        return $decoded;
    }

    /**
     * Executes a GitHub GraphQL query (POST /graphql).
     * Requires the global [GitHub] token - GraphQL has no anonymous access.
     * Shares the authenticated REST rate-limit backoff flag: a personal token
     * has one quota pool across REST and GraphQL.
     *
     * @param array<string, mixed> $variables
     * @return array<mixed, mixed> The `data` object
     */
    public function graphql(string $query, array $variables = []): array
    {
        if ($this->token === null) {
            throw new \ServerException('GitHub GraphQL API requires a token. Set [GitHub] token in .bridges.');
        }

        $cacheKey = 'github_rate_limit_auth';

        if ($this->cache->get($cacheKey) === true) {
            $this->logger->info('github: Internal rate limit (authenticated)');
            throw new \RateLimitException('Internal github rate limit (authenticated)');
        }

        $this->logger->info('github: github_client->graphql()');

        $headers = [
            'Accept' => 'application/vnd.github+json',
            'Authorization' => 'Bearer ' . $this->token,
            'Content-Type' => 'application/json',
        ];
        $body = Json::encode(['query' => $query, 'variables' => $variables], false);

        try {
            /** @var Response $response */
            $response = getContents(self::BASE . '/graphql', $headers, [CURLOPT_POSTFIELDS => $body], true);

            $limit = ($response->getHeader('x-ratelimit-limit') ?? 'unknown');
            $remaining = ($response->getHeader('x-ratelimit-remaining') ?? 'unknown');
            $used = ($response->getHeader('x-ratelimit-used') ?? 'unknown');
            $reset = ($response->getHeader('x-ratelimit-reset') ?? 'unknown');

            $this->logger->info(sprintf(
                'github: graphql limit=%s, remaining=%s, used=%s, reset=%s (authenticated)',
                $limit,
                $remaining,
                $used,
                $reset
            ));

            if ($remaining === '0') {
                $this->logger->info('github: REAL rate limit (0 remaining) - graphql');
                $this->cache->set($cacheKey, true, 60 * 60);
                throw new \RateLimitException('REAL github rate limit (0 remaining) - graphql');
            }
        } catch (\HttpException $e) {
            $code = $e->getCode();

            if ($code === 401) {
                $this->logger->error('github: GraphQL authentication failed');
                throw new \Exception('Auth failed', $code, $e);
            }

            if (in_array($code, [403, 429], true) === true) {
                $remainingRaw = $e->response?->getHeader('x-ratelimit-remaining');
                $remaining = is_string($remainingRaw) === true ? $remainingRaw : null;

                // Same primary/secondary distinction as fetch(): only a primary
                // rate limit arms the shared hour-long backoff.
                if ($code === 429 || $remaining === '0') {
                    $this->logger->info('github: REAL rate limit - graphql');
                    $this->cache->set($cacheKey, true, 60 * 60);
                    throw new \RateLimitException('REAL github rate limit - graphql');
                }

                $this->logger->warning(sprintf('github: graphql forbidden (code %d, remaining=%s), not a primary rate limit', $code, $remaining ?? 'unknown'));
                throw $e;
            }

            throw $e;
        }

        $decoded = Json::decode($response->getBody());
        if (is_array($decoded) === false) {
            throw new \Exception('Invalid JSON response from GitHub GraphQL API');
        }

        // GraphQL reports application errors (including RATE_LIMITED) with HTTP 200.
        $errors = $decoded['errors'] ?? null;
        if (is_array($errors) === true && $errors !== []) {
            $first = $errors[0] ?? null;
            $message = is_array($first) === true && is_string($first['message'] ?? null) === true ? $first['message'] : 'unknown error';
            $type = is_array($first) === true ? ($first['type'] ?? null) : null;

            if ($type === 'RATE_LIMITED') {
                $this->logger->info('github: REAL rate limit - graphql errors[]');
                $this->cache->set($cacheKey, true, 60 * 60);
                throw new \RateLimitException('REAL github rate limit - graphql: ' . $message);
            }

            $this->logger->error(sprintf('github: graphql error: %s', $message));
            throw new \Exception('GitHub GraphQL error: ' . $message);
        }

        $data = $decoded['data'] ?? null;
        if (is_array($data) === false) {
            throw new \Exception('Missing data in GitHub GraphQL response');
        }
        return $data;
    }

    /**
     * Converts bare URLs in HTML text to clickable <a> tags.
     * Works reliably even inside <code>, <pre>, and table cells.
     */
    public static function linkifyBareUrls(string $html): string
    {
        $parts = preg_split('#(<[^>]+>)#', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $html;
        }

        $inAnchor = false;
        $result = '';

        foreach ($parts as $part) {
            if (str_starts_with($part, '<') === true) {
                $result .= $part;
                if (preg_match('#^<(/?)a[\s>]#i', $part, $m) === 1) {
                    $inAnchor = $m[1] === '';
                }
                continue;
            }

            if ($inAnchor === true) {
                $result .= $part;
                continue;
            }

            $linked = preg_replace(
                '#(https?://[^\s<>"\']+)#i',
                '<a href="$1" target="_blank" rel="noopener">$1</a>',
                $part
            );
            $result .= $linked ?? $part;
        }

        return $result;
    }

    /**
     * Applies GitHub-style rendering to markdown content:
     * - @mentions → profile links
     * - #issue references → repo issue links
     * - emoji shortcodes removed
     * - tables styled with borders
     * - bare URLs linkified
     */
    public static function renderGitHubMarkdown(string $markdown, string $owner, string $repo): string
    {
        if ($markdown === '') {
            return '';
        }

        $result = preg_replace(
            '/(?<!\w)@([a-zA-Z0-9](?:[a-zA-Z0-9]|-(?=[a-zA-Z0-9])){0,38})(?!\w)/',
            '[@$1](https://github.com/$1)',
            $markdown
        );
        $markdown = $result ?? $markdown;

        $repoUrl = sprintf('%s/%s/%s/issues', self::URI, rawurlencode($owner), rawurlencode($repo));
        $result = preg_replace(
            '/(?<![\w&])#(\d+)(?![\w;])/',
            '[#$1](' . $repoUrl . '/$1)',
            $markdown
        );
        $markdown = $result ?? $markdown;

        $result = preg_replace('/:[a-zA-Z_+\-][a-zA-Z0-9_+\-]*:/', '', $markdown);
        $markdown = $result ?? $markdown;

        $parsedown = new \Parsedown();
        $parsedown->setSafeMode(false);
        $parsedown->setMarkupEscaped(false);

        $html = $parsedown->text($markdown);

        $replacements = [
            '<table>' => '<table border="1" cellpadding="6" cellspacing="0" style="border-collapse:collapse;border:1px solid #d0d7de;margin:12px 0">',
            '<th>'    => '<th style="background-color:#f6f8fa;padding:6px 13px;border:1px solid #d0d7de;text-align:left;font-weight:bold">',
            '<td>'    => '<td style="padding:6px 13px;border:1px solid #d0d7de">',
        ];
        $html = str_replace(array_keys($replacements), array_values($replacements), $html);

        return self::linkifyBareUrls($html);
    }
}
