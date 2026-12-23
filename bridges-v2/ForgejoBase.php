<?php

declare(strict_types=1);

namespace RSSBridge\Bridges;

use RSSBridge\BridgeAbstract;
use RSSBridge\Utils\Json;
use RSSBridge\Utils\Url;

use function break_annoying_html_tags;
use function e;
use function markdownToHtml;
use function matches_keyword_rules;
use function media_embed_parse_size;
use function media_embed_url_to_data_uri;
use function urljoin;

/**
 * Shared logic for Forgejo/Gitea-based forges (Codeberg, LibreWolf, any public
 * instance). Children declare the 'proxy' and 'embed_images' parameters and
 * call collectReleases().
 */
abstract class ForgejoBase extends BridgeAbstract
{
    public const NAME = 'Forgejo';
    public const URI = 'https://forgejo.org/';
    public const DESCRIPTION = 'Base bridge for Forgejo/Gitea-based forges';
    public const MAINTAINER = 'LordArrin';
    public const CACHE_TIMEOUT = 1800;

    public const CONFIGURATION = [
        'api_token' => ['required' => false],
    ];

    protected const int DEFAULT_LIMIT = 5;
    protected const int MAX_LIMIT = 50;
    protected const string DEFAULT_PROXY_PROFILE = 'direct';

    private const int API_LIMIT = 50;
    private const int MAX_PAGES = 5;
    private const int PROXY_TIMEOUT_MS = 120000;
    private const int INSTANCE_CACHE_TTL = 86400;
    private const int EMBED_CACHE_TTL = 604800;
    private const string EMBED_MAX_SIZE = '2m';

    protected const array CSS = [
        'ul' => 'list-style-type:disc;margin:8px 0;padding-left:24px',
        'li' => 'margin:4px 0',
    ];

    protected function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return $profile === 'cf' ? $profile : self::DEFAULT_PROXY_PROFILE;
    }

    protected function shouldEmbedImages(): bool
    {
        $mode = (string) $this->getInput('embed_images');

        return match ($mode) {
            'on' => true,
            'off' => false,
            default => $this->getProfile() !== self::DEFAULT_PROXY_PROFILE,
        };
    }

    protected function embedImage(string $url): string
    {
        $profile = $this->getProfile();

        return media_embed_url_to_data_uri(
            $url,
            $this->cache,
            self::EMBED_CACHE_TTL,
            media_embed_parse_size(self::EMBED_MAX_SIZE),
            $profile !== self::DEFAULT_PROXY_PROFILE ? $profile : null,
            $this->logger,
            1,
            ['timeout' => self::PROXY_TIMEOUT_MS]
        );
    }

    protected function downloadsMode(): string
    {
        return match (strtolower(trim((string) $this->getInput('downloads_mode')))) {
            'hide' => 'hide',
            'enclosures' => 'enclosures',
            default => 'inline',
        };
    }

    /**
     * @param list<string> $headers
     */
    protected function fetchContents(string $url, array $headers = [], int $cacheTtl = self::CACHE_TIMEOUT): string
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
     * @return list<mixed>
     */
    protected function fetchJson(string $url): array
    {
        $headers = ['Accept: application/json'];
        $token = $this->getOption('api_token');
        if (is_string($token) === true && trim($token) !== '') {
            $headers[] = 'Authorization: token ' . trim($token);
        }

        $body = $this->fetchContents($url, $headers);
        $trimmed = ltrim($body);
        if ($trimmed === '' || (str_starts_with($trimmed, '[') === false && str_starts_with($trimmed, '{') === false)) {
            throwServerException('Forgejo/Gitea API returned a non-JSON response (anti-bot challenge or incorrect URL). Verify the repository URL, or select the Cloudflare WARP proxy profile.');
        }

        $data = Json::decode($body);
        if (is_array($data) === false || array_is_list($data) === false) {
            throwServerException('Forgejo/Gitea API returned an unexpected response.');
        }

        return $data;
    }

    /**
     * Parse a repository URL on any instance into [host, owner, repo].
     * Accepts URLs with or without /releases (or deeper paths), ports, .git suffix.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    protected function repoFromUrl(string $url): ?array
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        if (is_array($parts) === false || isset($parts['scheme'], $parts['host']) === false) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        $path = trim($parts['path'] ?? '', '/');
        if ($path === '') {
            return null;
        }

        $segments = explode('/', $path);
        if (count($segments) < 2) {
            return null;
        }

        $owner = rawurldecode($segments[0]);
        $repoName = rawurldecode($segments[1]);
        if (str_ends_with($repoName, '.git') === true) {
            $repoName = substr($repoName, 0, -4);
        }
        if ($owner === '' || $repoName === '') {
            return null;
        }

        $host = $scheme . '://' . $parts['host'];
        if (isset($parts['port']) === true) {
            $host .= ':' . $parts['port'];
        }

        return [$host, $owner, $repoName];
    }

    /**
     * Verify the host exposes a Gitea-compatible API via /api/v1/version.
     * Forgejo reports "X.Y.Z+gitea-A.B.C"; plain Gitea reports a bare semver.
     * Result cached per host; a 404 means it is not a Forgejo/Gitea instance.
     */
    protected function assertForgejoInstance(string $host): void
    {
        $cacheKey = 'instance_' . md5($host);
        $cached = $this->loadCacheValue($cacheKey);
        if (is_string($cached) === true && $cached !== '') {
            return;
        }

        try {
            $data = Json::decode($this->fetchContents($host . '/api/v1/version', ['Accept: application/json']));
        } catch (\HttpException $e) {
            if ($e->getCode() === 404) {
                throwClientException(sprintf('%s does not expose a Forgejo/Gitea API (/api/v1/version returned 404). Check the repository URL.', $host));
            }
            throw $e;
        } catch (\JsonException) {
            throwServerException(sprintf('%s returned a non-JSON API response (anti-bot challenge?). Select the Cloudflare WARP proxy profile.', $host));
        }

        $version = is_array($data) === true ? ($data['version'] ?? null) : null;
        if (is_string($version) === true && preg_match('/^\d+\.\d+/', $version) === 1) {
            $software = str_contains(strtolower($version), 'gitea') === true ? 'forgejo' : 'gitea';
            $this->saveCacheValue($cacheKey, $software, self::INSTANCE_CACHE_TTL);
            return;
        }

        throwClientException(sprintf('%s is not a Forgejo/Gitea instance.', $host));
    }

    protected function collectReleases(string $host, string $owner, string $repo, int $limit, bool $includePrereleases, string $mode, string $filter): void
    {
        for ($page = 1; $page <= self::MAX_PAGES && count($this->items) < $limit; $page++) {
            $url = sprintf('%s/api/v1/repos/%s/%s/releases?limit=%d&page=%d', $host, rawurlencode($owner), rawurlencode($repo), self::API_LIMIT, $page);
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

                $this->items[] = $this->buildItem($release, $host, $owner, $repo, $mode, $filter);
                if (count($this->items) >= $limit) {
                    break;
                }
            }

            if (count($releases) < self::API_LIMIT) {
                break;
            }
        }

        if ($this->items === []) {
            throwServerException('No releases found for this repository (or all were filtered out).');
        }
    }

    /**
     * @param array<string, mixed> $release
     * @return array<string, mixed>
     */
    protected function buildItem(array $release, string $host, string $owner, string $repo, string $mode, string $filter): array
    {
        $tag = $this->text($release['tag_name'] ?? null);
        $name = $this->text($release['name'] ?? null);
        $title = $name !== '' ? $name : ($tag !== '' ? $tag : 'Release');

        $uri = $this->absoluteUrl($host, $this->text($release['html_url'] ?? null));
        if ($uri === '') {
            $uri = sprintf('%s/%s/%s/releases/tag/%s', $host, rawurlencode($owner), rawurlencode($repo), rawurlencode($tag));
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

        $content = $this->buildContent($release, $mode, $filter, $uri);
        if ($content === '') {
            $content = e($title);
        }

        $item = [
            'uri' => $uri,
            'title' => $title,
            'author' => $author,
            'content' => $content,
            'categories' => $categories,
            'uid' => (string) ($release['id'] ?? $uri),
        ];

        $timestamp = $this->timestamp($release['published_at'] ?? null);
        if ($timestamp === 0) {
            $timestamp = $this->timestamp($release['created_at'] ?? null);
        }
        if ($timestamp > 0) {
            $item['timestamp'] = $timestamp;
        }

        if ($mode === 'enclosures') {
            $urls = array_column($this->assets($release, $filter), 'url');
            if ($urls !== []) {
                $item['enclosures'] = array_values(array_unique($urls));
            }
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $release
     */
    protected function buildContent(array $release, string $mode, string $filter, string $baseUrl): string
    {
        $content = '';
        if (($release['prerelease'] ?? false) === true) {
            $content .= '<p><em>This is a pre-release.</em></p>';
        }

        $body = $this->text($release['body'] ?? null);
        if ($body !== '') {
            $body = str_replace(["\r\n", "\r"], "\n", $body);
            $body = preg_replace('/^\s*\(Built by workflow.*$/m', '', $body) ?? $body;
            $body = preg_replace('/^\s*Built by workflow.*$/m', '', $body) ?? $body;
            $body = preg_replace('/\n{3,}/', "\n\n", $body) ?? $body;
            $body = trim($body);

            if ($body !== '') {
                $html = markdownToHtml($body, ['breaksEnabled' => false, 'markupEscaped' => true, 'urlsLinked' => true]);
                $html = break_annoying_html_tags($html);
                $html = preg_replace('/<ul([^>]*)>/', '<ul$1 style="' . self::CSS['ul'] . '">', $html) ?? $html;
                $html = preg_replace('/<li([^>]*)>/', '<li$1 style="' . self::CSS['li'] . '">', $html) ?? $html;
                $html = $this->processImages($html, $baseUrl);
                $content .= '<div>' . $html . '</div>';
            }
        }

        if ($mode === 'inline') {
            $content .= $this->downloadsHtml($release, $filter);
        }

        return $content;
    }

    /**
     * Absolutize changelog image URLs against the release page and, when
     * embedding is enabled, inline them as data URIs through the active profile.
     */
    protected function processImages(string $html, string $baseUrl): string
    {
        $fragment = parseHtmlFragment($html);
        if ($fragment === null) {
            return $html;
        }

        $body = $fragment->querySelector('body');
        if ($body === null) {
            return $html;
        }

        $embed = $this->shouldEmbedImages();
        foreach ($body->querySelectorAll('img[src]') as $img) {
            $src = trim($img->getAttribute('src') ?? '');
            if ($src === '' || str_starts_with($src, 'data:') === true) {
                continue;
            }

            $src = urljoin($baseUrl, $src);
            if ($embed === true) {
                $src = $this->embedImage($src);
            }
            $img->setAttribute('src', $src);
        }

        return $body->innerHTML;
    }

    /**
     * @param array<string, mixed> $release
     * @return list<array{name: string, url: string, size: int, downloads: int}>
     */
    protected function assets(array $release, string $filter): array
    {
        $result = [];
        $assets = $release['assets'] ?? null;
        if (is_array($assets) === false) {
            return $result;
        }

        foreach ($assets as $asset) {
            if (is_array($asset) === false) {
                continue;
            }
            $url = $this->text($asset['browser_download_url'] ?? null);
            if ($url === '') {
                continue;
            }
            $name = $this->text($asset['name'] ?? null);
            if ($name === '') {
                $name = $this->urlBasename($url);
            }
            if ($this->passesFilter($name, $filter) === false) {
                continue;
            }
            $result[] = [
                'name' => $name,
                'url' => $url,
                'size' => isset($asset['size']) === true && is_int($asset['size']) === true ? $asset['size'] : 0,
                'downloads' => isset($asset['download_count']) === true && is_int($asset['download_count']) === true ? $asset['download_count'] : 0,
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $release
     */
    protected function downloadsHtml(array $release, string $filter): string
    {
        $entries = [];
        foreach ($this->assets($release, $filter) as $asset) {
            $meta = [];
            if ($asset['size'] > 0) {
                $meta[] = Url::formatBytes($asset['size']);
            }
            if ($asset['downloads'] > 0) {
                $meta[] = number_format($asset['downloads']) . ' downloads';
            }
            $entries[] = '<li style="' . self::CSS['li'] . '"><a href="' . e($asset['url']) . '">' . e($asset['name']) . '</a>'
                . ($meta !== [] ? ' <small>(' . e(implode(', ', $meta)) . ')</small>' : '') . '</li>';
        }

        if (($release['hide_archive_links'] ?? false) !== true) {
            foreach (['zipball_url' => 'Source code (zip)', 'tarball_url' => 'Source code (tar.gz)'] as $key => $label) {
                $url = $this->text($release[$key] ?? null);
                if ($url !== '' && $this->passesFilter($this->urlBasename($url), $filter) === true) {
                    $entries[] = '<li style="' . self::CSS['li'] . '"><a href="' . e($url) . '">' . e($label) . '</a></li>';
                }
            }
        }

        if ($entries === []) {
            return '';
        }

        return '<p><strong>Downloads</strong></p><ul style="' . self::CSS['ul'] . '">' . implode('', $entries) . '</ul>';
    }

    protected function passesFilter(string $name, string $rules): bool
    {
        return $rules === '' || matches_keyword_rules($name, $rules) === true;
    }

    protected function absoluteUrl(string $host, string $url): string
    {
        $url = trim($url);

        return $url === '' ? '' : urljoin($host . '/', $url);
    }

    protected function urlBasename(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) === true ? basename($path) : '';
    }

    protected function text(mixed $value): string
    {
        return is_string($value) === true ? trim($value) : '';
    }

    protected function timestamp(mixed $value): int
    {
        if (is_string($value) === true && $value !== '') {
            $parsed = strtotime($value);
            if ($parsed !== false) {
                return $parsed;
            }
        }

        return 0;
    }
}
