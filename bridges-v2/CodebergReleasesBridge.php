<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;

use function break_annoying_html_tags;
use function e;
use function markdownToHtml;
use function matches_keyword_rules;
use function urljoin;

final class CodebergReleasesBridge extends BridgeAbstract
{
    public const NAME = 'Codeberg Releases';
    public const URI = 'https://codeberg.org/';
    public const DESCRIPTION = 'Returns releases for a Codeberg repository with changelogs and downloads';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 3600;

    public const PARAMETERS = [
        '' => [
            'owner' => [
                'name' => 'Owner',
                'title' => 'User or organization',
                'exampleValue' => 'Librelancer',
                'required' => true,
                'pattern' => '[A-Za-z0-9_.-]+',
            ],
            'repo' => [
                'name' => 'Repository',
                'exampleValue' => 'Librelancer',
                'required' => true,
                'pattern' => '[A-Za-z0-9_.-]+',
            ],
            'limit' => [
                'name' => 'Maximum releases',
                'type' => 'number',
                'defaultValue' => 5,
                'required' => true,
            ],
            'include_prereleases' => [
                'name' => 'Pre-releases',
                'type' => 'list',
                'values' => ['Include' => '1', 'Exclude' => '0'],
                'defaultValue' => '1',
            ],
            'downloads_mode' => [
                'name' => 'Download links',
                'type' => 'list',
                'values' => ['Hide' => 'hide', 'Inline' => 'inline', 'Enclosures' => 'enclosures'],
                'defaultValue' => 'inline',
            ],
            'downloads_filter' => [
                'name' => 'Filter downloads',
                'title' => 'Comma-separated patterns (OR). + joins with AND, * is a wildcard, -prefix excludes. Empty shows all.',
                'type' => 'text',
                'exampleValue' => 'librelancer-20*win64.zip',
                'required' => false,
            ],
            'proxy' => [
                'name' => 'Proxy profile',
                'type' => 'list',
                'values' => [
                    'Direct (no proxy)' => 'direct',
                    'Cloudflare WARP' => 'cf',
                ],
                'defaultValue' => self::DEFAULT_PROXY_PROFILE,
                'title' => 'Server-side profile used for every request. Configure PROXY_PROFILE_CF_PROXY_URL first',
            ],
        ],
    ];

    private const int API_LIMIT = 50;
    private const int MAX_PAGES = 5;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const string DEFAULT_PROXY_PROFILE = 'direct';

    public function collectData(): void
    {
        [$owner, $repo] = $this->repository();
        $this->validateSlug($owner);
        $this->validateSlug($repo);

        $limit = (int) ($this->getInput('limit') ?? 5);
        $limit = clamp($limit, 1, 50);

        $includePrereleases = (string) $this->getInput('include_prereleases') !== '0';
        $downloadsMode = (string) $this->getInput('downloads_mode');
        $downloadsFilter = trim((string) $this->getInput('downloads_filter'));

        for ($page = 1; $page <= self::MAX_PAGES && count($this->items) < $limit; ++$page) {
            $url = sprintf(
                '%s/api/v1/repos/%s/%s/releases?limit=%d&page=%d',
                rtrim(self::URI, '/'),
                rawurlencode($owner),
                rawurlencode($repo),
                self::API_LIMIT,
                $page
            );

            $releases = $this->fetchJson($url);

            if ($releases === []) {
                break;
            }

            foreach ($releases as $release) {
                if (is_array($release) === false || ($release['draft'] ?? false) === true) {
                    continue;
                }

                if ($includePrereleases === false && ($release['prerelease'] ?? false) === true) {
                    continue;
                }

                $this->items[] = $this->buildItem($release, $owner, $repo, $downloadsMode, $downloadsFilter);

                if (count($this->items) >= $limit) {
                    break;
                }
            }

            if (count($releases) < self::API_LIMIT) {
                break;
            }
        }
    }

    public function getURI(): string
    {
        [$owner, $repo] = $this->repository();

        if ($owner !== '' && $repo !== '') {
            return sprintf('%s%s/%s/releases', self::URI, rawurlencode($owner), rawurlencode($repo));
        }

        return self::URI;
    }

    public function getName(): string
    {
        [$owner, $repo] = $this->repository();

        if ($owner !== '' && $repo !== '') {
            return sprintf('%s/%s releases', $owner, $repo);
        }

        return self::NAME;
    }

    /**
     * @return list<string>
     */
    private function repository(): array
    {
        return [
            trim((string) $this->getInput('owner')),
            trim((string) $this->getInput('repo')),
        ];
    }

    private function validateSlug(string $value): void
    {
        if (preg_match('/^[A-Za-z0-9_.-]+$/', $value) !== 1) {
            throwClientException('Owner and repository may contain letters, digits, dot, dash and underscore only.');
        }
    }

    private function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return $profile === 'cf' ? $profile : self::DEFAULT_PROXY_PROFILE;
    }

    /**
     * @param list<string> $headers
     */
    private function fetchContents(string $url, array $headers = [], int $cacheTtl = self::CACHE_TIMEOUT): string
    {
        $profile = $this->getProfile();
        if ($profile === self::DEFAULT_PROXY_PROFILE) {
            return getContents($url, $headers);
        }

        return getProtectedContents($url, $profile, [
            'headers' => $headers,
            'timeout' => self::PROXY_TIMEOUT_MS,
            'cache_ttl' => $cacheTtl,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchJson(string $url): array
    {
        $headers = ['Accept: application/json', 'User-Agent: RSS-Bridge CodebergReleasesBridge'];
        $body = $this->fetchContents($url, $headers);
        $trimmed = ltrim($body);
        if ($trimmed === '' || (str_starts_with($trimmed, '[') === false && str_starts_with($trimmed, '{') === false)) {
            throwServerException('Codeberg API returned a non-JSON response (anti-bot challenge or incorrect URL). Verify the repository and that the instance is reachable.');
        }
        $data = Json::decode($body);
        if (is_array($data) === false || array_is_list($data) === false) {
            throwServerException('Codeberg API returned an unexpected response.');
        }
        /** @var list<array<string, mixed>> $data */
        return $data;
    }

    private function passesFilter(string $name, string $rules): bool
    {
        if ($rules === '') {
            return true;
        }

        return matches_keyword_rules($name, $rules);
    }

    /**
     * @param array<string, mixed> $release
     * @return array<string, mixed>
     */
    private function buildItem(array $release, string $owner, string $repo, string $downloadsMode, string $downloadsFilter): array
    {
        $tag = (string) ($release['tag_name'] ?? '');
        $name = trim((string) ($release['name'] ?? ''));

        if ($name !== '') {
            $title = $name;
        } elseif ($tag !== '') {
            $title = $tag;
        } else {
            $title = 'Release';
        }

        $uri = $this->absoluteUrl((string) ($release['html_url'] ?? ''));

        if ($uri === '') {
            $uri = sprintf(
                '%s%s/%s/releases/tag/%s',
                self::URI,
                rawurlencode($owner),
                rawurlencode($repo),
                rawurlencode($tag)
            );
        }

        $timestamp = strtotime((string) ($release['published_at'] ?? $release['created_at'] ?? ''));
        if ($timestamp === false) {
            $timestamp = time();
        }

        $author = $owner;
        $authorData = $release['author'] ?? null;
        if (is_array($authorData) === true && isset($authorData['login']) === true && is_string($authorData['login']) === true) {
            $author = $authorData['login'];
        }

        $categories = [];
        if ($tag !== '') {
            $categories[] = $tag;
        }
        if (($release['prerelease'] ?? false) === true) {
            $categories[] = 'pre-release';
        }

        $content = $this->buildContent($release, $downloadsMode, $downloadsFilter);
        if ($content === '') {
            $content = e($title);
        }

        $enclosures = [];
        if ($downloadsMode === 'enclosures') {
            $enclosures = $this->extractEnclosures($release, $downloadsFilter);
        }

        return [
            'uri' => $uri,
            'title' => $title,
            'timestamp' => $timestamp,
            'author' => $author,
            'content' => $content,
            'enclosures' => $enclosures,
            'categories' => $categories,
            'uid' => (string) ($release['id'] ?? $uri),
        ];
    }

    private function absoluteUrl(string $url): string
    {
        $url = trim($url);

        return $url === '' ? '' : urljoin(self::URI, $url);
    }

    /**
     * @param array<string, mixed> $release
     * @return list<string>
     */
    private function extractEnclosures(array $release, string $downloadsFilter): array
    {
        $assets = array_filter((array) ($release['assets'] ?? []), is_array(...));
        $urls = [];

        foreach ($assets as $asset) {
            $assetName = trim((string) ($asset['name'] ?? ''));
            $assetUrl = $this->absoluteUrl((string) ($asset['browser_download_url'] ?? ''));

            if ($assetUrl === '') {
                continue;
            }

            $nameForFilter = $assetName;

            if ($nameForFilter === '') {
                $path = parse_url($assetUrl, PHP_URL_PATH);
                $nameForFilter = is_string($path) === true ? basename($path) : '';
            }

            if ($this->passesFilter($nameForFilter, $downloadsFilter) === true) {
                $urls[] = $assetUrl;
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * @param array<string, mixed> $release
     */
    private function buildContent(array $release, string $downloadsMode, string $downloadsFilter): string
    {
        $content = '';

        if (($release['prerelease'] ?? false) === true) {
            $content .= '<p><em>This is a pre-release.</em></p>';
        }

        $body = (string) ($release['body'] ?? '');

        if ($body !== '') {
            $body = str_replace(["\r\n", "\r"], "\n", $body);
            $body = preg_replace('/^\s*\(Built by workflow.*$/m', '', $body) ?? $body;
            $body = preg_replace('/^\s*Built by workflow.*$/m', '', $body) ?? $body;
            $body = preg_replace('/\n{3,}/', "\n\n", $body) ?? $body;
            $body = preg_replace('/\n([*-] )/', "\n\n$1", $body) ?? $body;
            $body = trim($body);

            if ($body !== '') {
                $html = markdownToHtml($body, [
                    'breaksEnabled' => false,
                    'markupEscaped' => true,
                    'urlsLinked' => true,
                ]);

                $html = break_annoying_html_tags($html);

                $html = preg_replace(
                    '/<ul([^>]*)>/',
                    '<ul$1 style="list-style-type: disc; margin: 8px 0; padding-left: 24px;">',
                    $html
                ) ?? $html;
                $html = preg_replace(
                    '/<li([^>]*)>/',
                    '<li$1 style="margin: 4px 0;">',
                    $html
                ) ?? $html;

                $content .= sprintf('<div>%s</div>', $html);
            }
        }

        if ($downloadsMode === 'inline') {
            $content .= $this->buildDownloadsHtml($release, $downloadsFilter);
        }

        return $content;
    }

    /**
     * @param array<string, mixed> $release
     */
    private function buildDownloadsHtml(array $release, string $downloadsFilter): string
    {
        $items = [];

        foreach ((array) ($release['assets'] ?? []) as $asset) {
            if (is_array($asset) === false) {
                continue;
            }

            $url = $this->absoluteUrl((string) ($asset['browser_download_url'] ?? ''));

            if ($url === '') {
                continue;
            }

            $name = trim((string) ($asset['name'] ?? ''));

            if ($name === '') {
                $path = parse_url($url, PHP_URL_PATH);
                $name = is_string($path) === true ? basename($path) : '';
            }

            if ($this->passesFilter($name, $downloadsFilter) === false) {
                continue;
            }

            $meta = [];

            if (isset($asset['size']) === true && (float) $asset['size'] > 0.0) {
                $meta[] = $this->formatBytes((float) $asset['size']);
            }

            if (isset($asset['download_count']) === true && (int) $asset['download_count'] > 0) {
                $meta[] = sprintf('%s downloads', number_format((int) $asset['download_count']));
            }

            $items[] = sprintf(
                '<li><a href="%s">%s</a>%s</li>',
                e($url),
                e($name !== '' ? $name : 'download'),
                $meta !== [] ? ' <small>(' . e(implode(', ', $meta)) . ')</small>' : ''
            );
        }

        if ($items === []) {
            return '';
        }

        return '<h4>Downloads</h4><ul>' . implode('', $items) . '</ul>';
    }

    private function formatBytes(float $bytes): string
    {
        if ($bytes <= 0.0) {
            return '0 B';
        }

        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $index = max(0, min((int) floor(log($bytes, 1024)), count($units) - 1));
        $value = $bytes / (1024 ** $index);

        $decimals = 1;
        if ($index === 0 || $value >= 100.0) {
            $decimals = 0;
        }

        return sprintf(
            '%s %s',
            number_format($value, $decimals, '.', ''),
            $units[$index]
        );
    }
}
