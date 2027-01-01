<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\GithubClient;

use function break_annoying_html_tags;

final class GithubDiscussionBridge extends BridgeAbstract
{
    public const NAME = 'GitHub Discussion';
    public const URI = 'https://github.com/';
    public const DESCRIPTION = 'Returns the discussions or comments of a discussion of a GitHub project';
    public const MAINTAINER = 'No maintainer';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        'global' => [
            'u' => [
                'name' => 'User/project name',
                'exampleValue' => 'vercel',
                'required' => true,
            ],
            'p' => [
                'name' => 'Project name',
                'exampleValue' => 'next.js',
                'required' => true,
            ],
        ],
        'Project Discussions' => [],
        'Discussion comments' => [
            'i' => [
                'name' => 'Discussion number',
                'type' => 'number',
                'exampleValue' => '10640',
                'required' => true,
            ],
        ],
    ];

    public function collectData(): void
    {
        $owner = (string) $this->getInput('u');
        $repo = (string) $this->getInput('p');
        $client = GithubClient::create($this->cache, $this->logger);

        try {
            if ($this->queriedContext === 'Discussion comments') {
                $this->collectComments($client, $owner, $repo, (int) $this->getInput('i'));
            } else {
                $this->collectDiscussions($client, $owner, $repo);
            }
        } catch (\HttpException $e) {
            throw $e;
        } catch (\Exception $e) {
            throwServerException('GitHub API error: ' . $e->getMessage());
        }
    }

    public function getName(): string
    {
        $owner = (string) $this->getInput('u');
        $repo = (string) $this->getInput('p');
        if ($owner === '' || $repo === '') {
            return parent::getName();
        }

        $project = 'github.com/' . $owner . '/' . $repo;

        return match ($this->queriedContext) {
            'Project Discussions' => 'Project discussions: ' . $project,
            'Discussion comments' => 'Discussion comments: ' . $project . '/discussions/' . (int) $this->getInput('i'),
            default => parent::getName(),
        };
    }

    public function getURI(): string
    {
        $owner = (string) $this->getInput('u');
        $repo = (string) $this->getInput('p');
        if ($owner === '' || $repo === '') {
            return parent::getURI();
        }

        $uri = self::URI . rawurlencode($owner) . '/' . rawurlencode($repo) . '/discussions';

        return match ($this->queriedContext) {
            'Project Discussions' => $uri,
            'Discussion comments' => $uri . '/' . (int) $this->getInput('i'),
            default => parent::getURI(),
        };
    }

    private function collectDiscussions(GithubClient $client, string $owner, string $repo): void
    {
        foreach ($client->fetchDiscussions($owner, $repo) as $discussion) {
            $uri = (string) ($discussion['url'] ?? '');
            if ($uri === '') {
                continue;
            }

            $item = $this->baseItem($discussion, $uri);
            $title = trim((string) ($discussion['title'] ?? ''));
            $item['title'] = $title !== '' ? $title : 'Discussion #' . (int) ($discussion['number'] ?? 0);

            $category = $discussion['category'] ?? null;
            $categoryName = is_array($category) === true ? trim((string) ($category['name'] ?? '')) : '';
            if ($categoryName !== '') {
                $item['categories'] = [$categoryName];
            }

            $this->items[] = $item;
        }
    }

    private function collectComments(GithubClient $client, string $owner, string $repo, int $number): void
    {
        foreach ($client->fetchDiscussionComments($owner, $repo, $number) as $comment) {
            $uri = (string) ($comment['url'] ?? '');
            if ($uri === '') {
                continue;
            }

            $item = $this->baseItem($comment, $uri);
            $author = $item['author'];
            $item['title'] = 'Comment by ' . (is_string($author) === true && $author !== '' ? $author : 'ghost');
            $this->items[] = $item;
        }

        usort($this->items, static fn (array $a, array $b): int => ($b['timestamp'] ?? 0) <=> ($a['timestamp'] ?? 0));
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private function baseItem(array $node, string $uri): array
    {
        $author = $node['author'] ?? null;
        $login = is_array($author) === true ? (string) ($author['login'] ?? '') : '';

        $createdAt = $node['createdAt'] ?? null;
        $timestamp = is_string($createdAt) === true ? strtotime($createdAt) : false;

        return [
            'uri' => $uri,
            'uid' => $uri,
            'title' => '',
            'author' => $login !== '' ? $login : null,
            'timestamp' => $timestamp !== false ? $timestamp : time(),
            'content' => break_annoying_html_tags((string) ($node['bodyHTML'] ?? '')),
        ];
    }
}
