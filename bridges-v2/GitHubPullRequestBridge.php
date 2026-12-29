<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\GithubClient;

use function break_annoying_html_tags;

final class GitHubPullRequestBridge extends BridgeAbstract
{
    public const NAME = 'GitHub Pull Request';
    public const URI = 'https://github.com/';
    public const DESCRIPTION = 'Returns the pull requests or comments of a pull request of a GitHub project';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 86400;

    public const PARAMETERS = [
        'global' => [
            'u' => [
                'name' => 'User name',
                'exampleValue' => 'RSS-Bridge',
                'required' => true,
            ],
            'p' => [
                'name' => 'Project name',
                'exampleValue' => 'rss-bridge',
                'required' => true,
            ],
        ],
        'Project Pull Requests' => [
            'c' => [
                'name' => 'Show Pull Request Comments',
                'type' => 'checkbox',
                'defaultValue' => false,
                'title' => 'Show recent comments for all pull requests using Events API (one request)',
            ],
        ],
        'Pull Request comments' => [
            'i' => [
                'name' => 'Pull Request number',
                'type' => 'number',
                'exampleValue' => '2100',
                'required' => true,
            ],
        ],
    ];

    public function getName(): string
    {
        $owner = (string) $this->getInput('u');
        $repo = (string) $this->getInput('p');

        if ($owner !== '' && $repo !== '') {
            return sprintf('%s/%s - Pull Requests', $owner, $repo);
        }

        return parent::getName();
    }

    public function getURI(): string
    {
        $owner = $this->getInput('u');
        $repo = $this->getInput('p');

        if ($owner !== null && $repo !== null && (string) $owner !== '' && (string) $repo !== '') {
            return self::URI . rawurlencode($owner) . '/' . rawurlencode($repo) . '/pulls';
        }

        return parent::getURI();
    }

    public function collectData(): void
    {
        $owner = (string) $this->getInput('u');
        $repo = (string) $this->getInput('p');

        if ($owner === '' || $repo === '') {
            throwClientException('User name and Project name are required.');
        }

        $cache = $this->cache;
        $logger = $this->logger;
        if ($cache === null || $logger === null) {
            throwServerException('GitHub bridge requires cache and logger services.');
        }

        $client = new GithubClient($cache, $logger);

        $items = match ($this->queriedContext) {
            'Project Pull Requests' => $this->fetchProjectPullRequests($client, $owner, $repo),
            'Pull Request comments' => $this->fetchSinglePrComments($client, $owner, $repo, (int) $this->getInput('i')),
            default => [],
        };

        foreach ($items as $item) {
            $timestamp = strtotime((string) ($item['created_at'] ?? ''));
            if ($timestamp === false) {
                $timestamp = time();
            }

            $uri = (string) ($item['html_url'] ?? '');
            $id = is_scalar($item['id'] ?? null) === true ? (string) $item['id'] : '';
            $uid = $uri !== '' ? $uri : $id;
            if ($uid === '') {
                $uid = $owner . '/' . $repo . '|' . $timestamp . '|' . ($item['title'] ?? '');
            }

            $this->items[] = [
                'title' => (string) ($item['title'] ?? 'Untitled'),
                'uri' => $uri,
                'author' => (string) ($item['user']['login'] ?? ''),
                'timestamp' => $timestamp,
                'content' => $this->renderMarkdown((string) ($item['body'] ?? ''), $owner, $repo),
                'uid' => $uid,
            ];
        }

        if ($this->items === []) {
            throwServerException('No items found.');
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchProjectPullRequests(GithubClient $client, string $owner, string $repo): array
    {
        $showComments = (bool) $this->getInput('c');

        if ($showComments === false) {
            return $client->fetchPullRequests($owner, $repo);
        }

        $events = $client->fetchRepositoryEvents($owner, $repo);
        $comments = [];

        foreach ($events as $event) {
            if (($event['type'] ?? '') !== 'IssueCommentEvent') {
                continue;
            }

            $issue = $event['payload']['issue'] ?? [];
            if (isset($issue['pull_request']) === false) {
                continue;
            }

            $comment = $event['payload']['comment'] ?? [];
            if ($comment === []) {
                continue;
            }

            $comments[] = [
                'created_at' => $event['created_at'] ?? '',
                'html_url' => $comment['html_url'] ?? '',
                'user' => $comment['user'] ?? [],
                'body' => $comment['body'] ?? '',
                'title' => sprintf('[PR #%d] %s', $issue['number'] ?? 0, $issue['title'] ?? 'Comment'),
            ];
        }

        return $comments;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchSinglePrComments(GithubClient $client, string $owner, string $repo, int $id): array
    {
        $comments = $client->fetchPullRequestComments($owner, $repo, $id);

        return array_map(function (array $comment) use ($id): array {
            $comment['title'] = sprintf(
                'Comment by @%s on PR #%d',
                $comment['user']['login'] ?? 'unknown',
                $id
            );
            return $comment;
        }, $comments);
    }

    private function renderMarkdown(string $markdown, string $owner, string $repo): string
    {
        return break_annoying_html_tags(GithubClient::renderGitHubMarkdown($markdown, $owner, $repo));
    }
}
