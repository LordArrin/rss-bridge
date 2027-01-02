<?php

declare(strict_types=1);

namespace RSSBridge;

use RSSBridge\FeedParser;
use RSSBridge\Formats\MrssFormat;
use RSSBridge\Formats\AtomFormat;
use RSSBridge\Utils\Url;

use function media_embed_parse_size;
use function media_embed_url_to_data_uri;

/**
 * Abstract base class for bridges that expand an existing RSS/Atom feed.
 *
 * This class fetches a remote feed, parses it with {@see FeedParser},
 * and passes each item through {@see parseItem()} so that the extending
 * bridge can enrich or modify the item (e.g. fetch the full article body
 * from the original website).
 */
abstract class FeedExpander extends BridgeAbstract
{
    protected const string DEFAULT_PROXY_PROFILE = 'direct';
    protected const array PROXY_PROFILES = ['direct', 'cf', 'flaresolverr', 'trawl'];
    protected const int PROXY_TIMEOUT_MS = 120000;
    protected const int EMBED_CACHE_TTL = 604800;
    protected const string EMBED_MAX_SIZE = '2m';

    /**
     * Ready-made `proxy` parameter definition with every supported profile.
     * Reuse in PARAMETERS as `'proxy' => self::PROXY_PARAMETER`.
     *
     * @api template for future FeedExpander bridges
     */
    protected const array PROXY_PARAMETER = [
        'name' => 'Proxy profile',
        'type' => 'list',
        'values' => [
            'Direct (no proxy)' => 'direct',
            'Cloudflare WARP' => 'cf',
            'FlareSolverr' => 'flaresolverr',
            'Trawl' => 'trawl',
        ],
        'defaultValue' => self::DEFAULT_PROXY_PROFILE,
        'title' => 'Server-side profile used for every request. Configure the matching PROXY_PROFILE_* environment variables first',
    ];

    /**
     * Parsed feed data returned by {@see FeedParser::parseFeed()}.
     *
     * @var array<string, mixed>
     */
    private array $feed = [];

    /**
     * Fetches and parses the remote feed, populating the internal items list.
     *
     * Each parsed item is passed to {@see parseItem()} which may enrich it.
     * Items whose parsed result is `false` or an empty array are dropped.
     *
     * @param string $url Feed URL to fetch
     * @param int $maxItems Maximum number of items to keep (-1 means up to 999)
     * @param list<string> $headers Additional HTTP headers for the request
     *
     * @throws \Exception If the URL is empty, the response is empty, or the XML cannot be parsed
     */
    public function collectExpandableDatas(string $url, int $maxItems = -1, array $headers = []): void
    {
        if ($url === '') {
            throw new \Exception('There is no $url for this RSS expander');
        }

        if ($maxItems === -1) {
            $maxItems = 999;
        }

        $accept = [MrssFormat::MIME_TYPE, AtomFormat::MIME_TYPE, '*/*'];
        $httpHeaders = array_merge(['Accept: ' . implode(', ', $accept)], $headers);
        $xmlString = $this->fetchFeedContents($url, $httpHeaders);

        if ($xmlString === '') {
            throw new \Exception(sprintf('Unable to parse xml from `%s` because we got the empty string', $url), 10);
        }

        $feedParser = new FeedParser();
        try {
            $this->feed = $feedParser->parseFeed($xmlString);
        } catch (\Exception $e) {
            throw new \Exception(sprintf('Failed to parse xml from %s: %s', $url, Url::createSaneExceptionMessage($e)), $e->getCode(), $e);
        }

        $items = array_slice($this->feed['items'], 0, $maxItems);

        foreach ($items as $item) {
            $parsedItem = $this->parseItem($item);
            if ($parsedItem !== false && $parsedItem !== []) {
                $this->items[] = $parsedItem;
            }
        }
    }

    /**
     * Fetches the raw feed body. Proxy-aware by default: routes through the
     * selected server-side profile when a `proxy` parameter is set to a
     * non-direct value, otherwise uses the standard HTTP client. Override for
     * feed-specific behaviour.
     *
     * @param list<string> $headers
     */
    protected function fetchFeedContents(string $url, array $headers): string
    {
        return $this->fetchContents($url, $headers);
    }

    /**
     * Resolves the configured proxy profile ('direct' when unset or unknown).
     * Accepts every profile type supported by ProxyFactory.
     */
    protected function getProfile(): string
    {
        $profile = (string) $this->getInput('proxy');

        return in_array($profile, self::PROXY_PROFILES, true) === true ? $profile : self::DEFAULT_PROXY_PROFILE;
    }

    /**
     * Whether images should be embedded as data URIs (auto follows the proxy).
     */
    protected function shouldEmbedImages(): bool
    {
        $mode = (string) $this->getInput('embed_images');

        return match ($mode) {
            'on' => true,
            'off' => false,
            default => $this->getProfile() !== self::DEFAULT_PROXY_PROFILE,
        };
    }

    /**
     * Downloads a remote image and returns it as a data URI (original URL on failure).
     */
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

    /**
     * Embeds the image only when embedding is enabled; otherwise returns it unchanged.
     */
    protected function maybeEmbedImage(string $url): string
    {
        if ($url !== '' && $this->shouldEmbedImages() === true) {
            return $this->embedImage($url);
        }

        return $url;
    }

    /**
     * Fetches a URL through the selected proxy profile (or directly). Useful for
     * article/page requests inside parseItem(). Defaults to the bridge cache TTL.
     *
     * @param list<string> $headers
     */
    protected function fetchContents(string $url, array $headers = [], ?int $cacheTtl = null): string
    {
        $cacheTtl ??= static::CACHE_TIMEOUT;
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
     * Processes a single parsed feed item.
     *
     * Override this method in extending bridges to enrich the item
     * (for example, by fetching the full article HTML from the item's URI).
     *
     * The signature is fully typed. An override that never drops items may
     * narrow the return type to `array`; PHPStan level 8 requires the declared
     * return type to match what the method actually returns.
     *
     * @param array<string, mixed> $item Parsed feed item
     *
     * @return array<string, mixed>|false The (possibly modified) item, or false to drop it
     */
    protected function parseItem(array $item): array|false
    {
        return $item;
    }

    /**
     * Returns the feed URI, preferring the value from the parsed feed
     * and falling back to the parent implementation.
     */
    public function getURI(): string
    {
        $uri = $this->feed['uri'] ?? null;
        return is_string($uri) === true && $uri !== '' ? $uri : parent::getURI();
    }

    /**
     * Returns the feed title, preferring the value from the parsed feed
     * and falling back to the parent implementation.
     */
    public function getName(): string
    {
        $title = $this->feed['title'] ?? null;
        return is_string($title) === true && $title !== '' ? $title : parent::getName();
    }

    /**
     * Returns the feed icon URL, preferring the value from the parsed feed
     * and falling back to the parent implementation.
     */
    public function getIcon(): string
    {
        $icon = $this->feed['icon'] ?? null;
        return is_string($icon) === true && $icon !== '' ? $icon : parent::getIcon();
    }
}
