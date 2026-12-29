<?php

declare(strict_types=1);

namespace RSSBridge\Middlewares;

use RSSBridge\Caches\CacheInterface;
use RSSBridge\Http\FeedDeadline;
use RSSBridge\Http\Request;
use RSSBridge\Http\Response;

/**
 * HTTP caching layer for display requests: conditional 304, fresh/stale
 * serving, single-flight regeneration, a server-side backoff marker that
 * shields upstream during transient failures, and a short-lived negative
 * cache for permanent client errors.
 *
 * Contract with feed readers (verified against FreshRSS 1.30.4):
 *  - per-feed failures are never normalised to 429/503 and never carry
 *    Retry-After: FreshRSS turns those codes into a Retry-After cooldown
 *    (domain-wide when this instance is publicly reachable, per-URL on
 *    private networks) that would freeze feeds served by this instance;
 *  - responses advertise the FULL freshness lifetime as max-age plus the
 *    current Age (RFC 9111 current-age model). FreshRSS/SimplePie computes
 *    "max-age minus Age" itself and floors the result at cache_duration
 *    (default 800s), so subtracting Age here as well would double-count it;
 *  - stale/backoff responses carry must-revalidate, which lowers that floor
 *    to cache_duration_min (default 60s) so readers come back quickly;
 *  - the bookkeeping headers CACHE_TTL_HEADER and CACHE_GENERATED_HEADER are
 *    internal and are stripped from every outgoing response.
 */
final class CacheMiddleware implements Middleware
{
    public const string CACHE_TTL_HEADER = 'x-rssbridge-cache-ttl';
    public const string CACHE_GENERATED_HEADER = 'x-rssbridge-generated';
    private const int REGENERATION_LOCK_TTL = 120;
    private const int DEFAULT_MAX_AGE = 3600;

    /**
     * Hard cap for BOTH the advertised max-age and the storage TTL. Public so
     * DisplayAction clamps bridge CACHE_TIMEOUT / custom timeouts to the same
     * value, keeping server-side freshness and client-side max-age in sync.
     */
    public const int MAX_MAX_AGE = 86400;

    private const int COLD_WAIT_MS = 2000;
    private const int COLD_POLL_MS = 100;
    private const string BACKOFF_KEY_SUFFIX = '|backoff';
    private const string NEGATIVE_KEY_SUFFIX = '|negative';
    private const int STALE_MIN_MAX_AGE = 60;
    private const int NEGATIVE_CACHE_TTL = 60;
    private const int NEGATIVE_CACHE_JITTER = 120;
    private const int PRUNE_PROBABILITY = 100;

    public function __construct(private CacheInterface $cache)
    {
    }

    /**
     * Serves display requests from cache when possible and decorates every
     * response with the cache headers the reader is expected to honour.
     * Non-display actions only receive generic cache headers.
     */
    public function __invoke(Request $request, callable $next): Response
    {
        $action = $request->get('action', 'frontpage');
        if ($action !== 'display') {
            $response = $next($request);
            if ($response->getCode() === 200) {
                $maxAge = in_array($action, ['health', 'connectivity'], true) === true ? 0 : self::DEFAULT_MAX_AGE;
                $response = $this->attachCacheHeaders($response, $maxAge);
            }
            return $response;
        }

        $feedTimeoutRaw = getenv('FEED_TIMEOUT');
        $feedTimeout = ($feedTimeoutRaw !== false && $feedTimeoutRaw !== '' && (int) $feedTimeoutRaw > 0) ? (int) $feedTimeoutRaw : 18;
        FeedDeadline::begin($feedTimeout);

        $cacheKey = $request->getCacheKey();
        $customTimeoutEnabled = filter_var(getenv('CACHE_CUSTOM_TIMEOUT'), FILTER_VALIDATE_BOOLEAN);
        $bypassCache = $customTimeoutEnabled === true && self::toInt($request->get('_cache_timeout', -1), -1) === 0;

        $lockAcquired = false;

        if ($bypassCache === false) {
            $entry = $this->cache->getWithStale($cacheKey);
            $freshResponse = $entry['fresh'];

            if ($freshResponse instanceof Response) {
                return $this->serveCached($request, $freshResponse);
            }

            // Negative-cache replay for permanent client errors rendered as a
            // 200 error representation (ERROR_OUTPUT=feed/none). Stored under a
            // suffix key so the stale pool only ever holds real feed payloads.
            $negative = $this->cache->get($cacheKey . self::NEGATIVE_KEY_SUFFIX);
            if ($negative instanceof Response) {
                return $this->attachCacheHeaders($negative, 0);
            }

            $staleCandidate = $entry['stale'];
            $staleResponse = $staleCandidate instanceof Response ? $staleCandidate : null;

            $backoff = $this->readBackoff($cacheKey);
            if ($backoff !== null) {
                return $this->serveBackoff($backoff, $staleResponse);
            }

            if ($staleResponse !== null && $staleResponse->getCode() === 200) {
                if ($this->cache->acquireLock($cacheKey, self::REGENERATION_LOCK_TTL) === false) {
                    return $this->attachStaleHeaders($staleResponse, self::STALE_MIN_MAX_AGE);
                }
                $lockAcquired = true;
            } else {
                if ($this->cache->acquireLock($cacheKey, self::REGENERATION_LOCK_TTL) === true) {
                    $lockAcquired = true;
                } else {
                    $waited = $this->waitForFresh($cacheKey);
                    if ($waited !== null) {
                        return $this->serveCached($request, $waited);
                    }
                    return new Response(render(__DIR__ . '/../templates/error.html.php', [
                        'message' => 'The feed is being generated by another request and did not become ready in time. Please retry shortly.',
                    ]), 504, ['cache-control' => 'no-store']);
                }
            }
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            if ($lockAcquired === true) {
                $this->cache->releaseLock($cacheKey);
            }
            throw $e;
        }

        if ($lockAcquired === true) {
            $this->cache->releaseLock($cacheKey);
        }

        $code = $response->getCode();

        $backoffSeconds = self::toInt($request->getAttribute('_bridge_backoff'), 0);
        if ($backoffSeconds > 0) {
            $failureStatus = self::toInt($request->getAttribute('_bridge_failure_status'), $code === 200 ? 502 : $code);
            $this->writeBackoff($cacheKey, $failureStatus, $backoffSeconds);
        } elseif ($code === 200 && $request->getAttribute('_bridge_stale_data') !== true && $request->getAttribute('_bridge_error') !== true) {
            $this->clearBackoff($cacheKey);
            $this->cache->delete($cacheKey . self::NEGATIVE_KEY_SUFFIX);
        }

        if ($code === 200) {
            if ($request->getAttribute('_bridge_stale_data') === true) {
                $this->maybePrune();
                $maxAge = $backoffSeconds > 0 ? max(self::STALE_MIN_MAX_AGE, $backoffSeconds) : self::STALE_MIN_MAX_AGE;
                return $this->attachStaleHeaders($response, $maxAge);
            }

            // Permanent client errors rendered as 200 (ERROR_OUTPUT=feed/none)
            // bypass the status-code-based negative cache below; mirror it here
            // so a reader polling a dead URL does not hammer upstream.
            if (
                $request->getAttribute('_bridge_error') === true
                && $request->getAttribute('_bridge_permanent_error') === true
                && self::isPermanentClientError(self::toInt($request->getAttribute('_bridge_failure_status'), 0)) === true
            ) {
                $negativeTtl = self::NEGATIVE_CACHE_TTL + random_int(0, self::NEGATIVE_CACHE_JITTER);
                $this->cache->set($cacheKey . self::NEGATIVE_KEY_SUFFIX, $response, $negativeTtl);
            }

            $maxAge = $request->getAttribute('_bridge_error') === true ? 0 : $this->resolveMaxAge($request, $response);
            $response = $this->attachCacheHeaders($response, $maxAge, $response->getHeader('etag'), $this->responseAge($response));

            $this->maybePrune();
            return $response;
        }

        if ($bypassCache === false && self::isPermanentClientError($code) === true) {
            $ttl = self::NEGATIVE_CACHE_TTL + random_int(0, self::NEGATIVE_CACHE_JITTER);
            $this->cache->set($cacheKey, $response, $ttl);
        }

        $this->maybePrune();

        return $response
        ->withHeader('cache-control', 'no-store, no-cache, must-revalidate, max-age=0')
        ->withoutHeader(self::CACHE_TTL_HEADER)
        ->withoutHeader(self::CACHE_GENERATED_HEADER);
    }

    /**
     * Serves a stored response, answering 304 when the client validators still
     * match. Advertises the full freshness lifetime plus the current Age; the
     * reader derives the remaining lifetime itself (max-age minus Age).
     */
    private function serveCached(Request $request, Response $cached): Response
    {
        if ($cached->getCode() === 200) {
            $notModified = $this->createNotModifiedResponse($request, $cached);
            if ($notModified !== null) {
                return $notModified;
            }
        }

        return $this->attachCacheHeaders(
            $cached,
            $this->resolveMaxAge($request, $cached),
            $cached->getHeader('etag'),
            $this->responseAge($cached)
        );
    }

    /**
     * Reads an active backoff marker, or null when none is present.
     *
     * @return array{status: int, until: int}|null
     */
    private function readBackoff(string $cacheKey): ?array
    {
        $value = $this->cache->get($cacheKey . self::BACKOFF_KEY_SUFFIX);
        if (is_array($value) === false) {
            return null;
        }
        $status = self::toInt($value['status'] ?? null, 0);
        $until = self::toInt($value['until'] ?? null, 0);
        if ($status < 400 || $until <= time()) {
            return null;
        }
        return ['status' => $status, 'until' => $until];
    }

    /**
     * Arms a backoff marker so subsequent requests skip upstream entirely.
     * The status always comes from httpStatusFromException, which never
     * yields 429/503, so replaying it cannot cooldown a whole domain.
     */
    private function writeBackoff(string $cacheKey, int $status, int $seconds): void
    {
        $seconds = clamp($seconds, 1, self::MAX_MAX_AGE);
        $this->cache->set($cacheKey . self::BACKOFF_KEY_SUFFIX, [
            'status' => $status,
            'until' => time() + $seconds,
        ], $seconds);
    }

    /**
     * Clears the backoff marker after a successful fresh generation.
     */
    private function clearBackoff(string $cacheKey): void
    {
        $this->cache->delete($cacheKey . self::BACKOFF_KEY_SUFFIX);
    }

    /**
     * Serves a response during an active backoff window without touching
     * upstream: stale feed when available, otherwise the stored error code.
     *
     * @param array{status: int, until: int} $backoff
     */
    private function serveBackoff(array $backoff, ?Response $staleResponse): Response
    {
        if ($staleResponse !== null && $staleResponse->getCode() === 200) {
            $maxAge = max(self::STALE_MIN_MAX_AGE, $backoff['until'] - time());
            return $this->attachStaleHeaders($staleResponse, $maxAge);
        }

        $status = $backoff['status'];
        $label = Response::STATUS_CODES[$status] ?? 'Error';
        $body = render(__DIR__ . '/../templates/error.html.php', [
            'title' => sprintf('%d %s', $status, $label),
            'message' => 'The upstream source is temporarily unavailable. This feed is in a server-side backoff window and will retry automatically.',
        ]);

        return new Response($body, $status, [
            'cache-control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'pragma' => 'no-cache',
        ]);
    }

    /**
     * Waits for a concurrent regeneration to publish a fresh response,
     * bounded by the client budget (FEED_TIMEOUT).
     */
    private function waitForFresh(string $cacheKey): ?Response
    {
        $budgetMs = (int) min(self::COLD_WAIT_MS, FeedDeadline::clientRemaining() * 1000);
        $waited = 0;
        while ($waited < $budgetMs) {
            usleep(self::COLD_POLL_MS * 1000);
            $waited += self::COLD_POLL_MS;
            $entry = $this->cache->getWithStale($cacheKey);
            $fresh = $entry['fresh'];
            if ($fresh instanceof Response) {
                return $fresh;
            }
        }
        return null;
    }

    /**
     * Decorates a stale 200 response with short-lived cache headers.
     *
     * must-revalidate is intentional: FreshRSS floors a plain max-age at
     * cache_duration (default 800s) but lowers the floor to cache_duration_min
     * (default 60s) when must-revalidate is present, so the "come back soon"
     * hint is actually honoured. stale-while-revalidate is omitted because
     * RFC 9111 forbids serving stale without revalidation under
     * must-revalidate. Age is omitted (the short max-age already is the
     * remaining hint) and no Retry-After is emitted: FreshRSS ignores it on
     * 200 while the backoff is enforced server-side by the marker.
     */
    private function attachStaleHeaders(Response $stale, int $maxAge): Response
    {
        $maxAge = max(self::STALE_MIN_MAX_AGE, $maxAge);

        $headers = [
            'x-feed-stale' => '1',
            'cache-control' => sprintf('public, max-age=%d, must-revalidate', $maxAge),
            'expires' => gmdate('D, d M Y H:i:s \G\M\T', time() + $maxAge),
        ];

        foreach ($headers as $name => $value) {
            $stale = $stale->withHeader($name, $value);
        }

        return $stale
        ->withoutHeader(self::CACHE_TTL_HEADER)
        ->withoutHeader(self::CACHE_GENERATED_HEADER)
        ->withoutHeader('age')
        ->withoutHeader('retry-after');
    }

    /**
     * Opportunistic in-request pruning, kept for deployments without a
     * scheduled pruner. Set CACHE_INLINE_PRUNE=false once bin/cache-prune runs
     * from supervisor or cron: FileCache::prune() scans every entry and is too
     * expensive for the request path of a large cache.
     */
    private function maybePrune(): void
    {
        $raw = getenv('CACHE_INLINE_PRUNE');
        $enabled = ($raw === false || $raw === '') ? true : filter_var($raw, FILTER_VALIDATE_BOOLEAN);
        if ($enabled === false) {
            return;
        }

        if (random_int(1, self::PRUNE_PROBABILITY) === 1) {
            $this->cache->prune();
        }
    }

    /**
     * Builds a 304 when the client validators still match the stored entry.
     * If-None-Match takes precedence over If-Modified-Since (RFC 9110): a
     * present but non-matching ETag must produce a full 200 response.
     */
    private function createNotModifiedResponse(Request $request, Response $cached): ?Response
    {
        $etag = $cached->getHeader('etag');
        $lastModified = $cached->getHeader('last-modified');
        $maxAge = $this->resolveMaxAge($request, $cached);
        $age = $this->responseAge($cached);

        $ifNoneMatch = $request->server('HTTP_IF_NONE_MATCH');
        if ($etag !== null && $ifNoneMatch !== null && self::etagMatches($ifNoneMatch, $etag) === true) {
            return new Response('', 304, self::createNotModifiedHeaders([
                'etag' => $etag,
                'last-modified' => $lastModified,
            ], $maxAge, $age));
        }

        $ifModifiedSince = $request->server('HTTP_IF_MODIFIED_SINCE');
        if ($ifNoneMatch !== null) {
            return null;
        }

        if ($ifModifiedSince !== null && $lastModified !== null) {
            $lastModifiedTimestamp = strtotime($lastModified);
            $modifiedSince = strtotime($ifModifiedSince);
            if ($lastModifiedTimestamp !== false && $modifiedSince !== false && $lastModifiedTimestamp <= $modifiedSince) {
                $modificationTimeGMT = gmdate('D, d M Y H:i:s \G\M\T', $lastModifiedTimestamp);
                return new Response('', 304, self::createNotModifiedHeaders([
                    'last-modified' => $modificationTimeGMT,
                    'etag' => $etag,
                ], $maxAge, $age));
            }
        }

        return null;
    }

    /**
     * Resolves the full freshness lifetime of a feed: the TTL resolved by
     * DisplayAction, else the TTL stored with the entry, else an explicit
     * custom timeout, else the default. Returns 0 for "do not cache".
     */
    private function resolveMaxAge(Request $request, ?Response $cached = null): int
    {
        $attribute = $request->getAttribute('_resolved_cache_timeout');
        if (is_int($attribute) === true) {
            if ($attribute <= 0) {
                return 0;
            }
            return min(self::MAX_MAX_AGE, $attribute);
        }

        if ($cached !== null) {
            $storedTtl = self::toInt($cached->getHeader(self::CACHE_TTL_HEADER), 0);
            if ($storedTtl > 0) {
                return clamp($storedTtl, 1, self::MAX_MAX_AGE);
            }
        }

        $customTimeoutEnabled = filter_var(getenv('CACHE_CUSTOM_TIMEOUT'), FILTER_VALIDATE_BOOLEAN);
        if ($customTimeoutEnabled === true) {
            $paramInt = self::toInt($request->get('_cache_timeout'), 0);
            if ($paramInt > 0) {
                return clamp($paramInt, 1, self::MAX_MAX_AGE);
            }
        }

        return self::DEFAULT_MAX_AGE;
    }

    /**
     * Age of a stored response in seconds, derived from the generation stamp
     * written by DisplayAction. Entries written before that stamp existed
     * report 0, which keeps their previous full-TTL behaviour.
     */
    private function responseAge(Response $response): int
    {
        $generated = self::toInt($response->getHeader(self::CACHE_GENERATED_HEADER), 0);
        if ($generated <= 0) {
            return 0;
        }
        return max(0, time() - $generated);
    }

    /**
     * Adds cache validators and lifetime headers to a response, or disables
     * caching entirely when the response is not a cacheable 200.
     *
     * $maxAge is the FULL freshness lifetime; $age is the current Age.
     * Expires mirrors the remaining lifetime (max-age minus Age) for
     * HTTP/1.0 caches, while max-age itself stays constant per RFC 9111.
     */
    private function attachCacheHeaders(Response $response, int $maxAge, ?string $etag = null, int $age = 0): Response
    {
        if ($response->getCode() === 200 && $maxAge > 0) {
            if (($etag === null || $etag === '') === true) {
                $etag = '"' . md5($response->getBody()) . '"';
            }

            $staleWhileRevalidate = max(self::REGENERATION_LOCK_TTL, intdiv($maxAge, 4));
            $remaining = max(1, $maxAge - $age);

            $response = $response
            ->withHeader('etag', $etag)
            ->withHeader('cache-control', sprintf('public, max-age=%d, stale-while-revalidate=%d', $maxAge, $staleWhileRevalidate))
            ->withHeader('expires', gmdate('D, d M Y H:i:s \G\M\T', time() + $remaining))
            ->withHeader('vary', 'Accept-Encoding')
            ->withoutHeader(self::CACHE_TTL_HEADER)
            ->withoutHeader(self::CACHE_GENERATED_HEADER);

            if ($age > 0) {
                $response = $response->withHeader('age', (string) $age);
            }

            return $response;
        }

        return $response
        ->withHeader('cache-control', 'no-store, no-cache, must-revalidate, max-age=0')
        ->withHeader('pragma', 'no-cache')
        ->withHeader('expires', gmdate('D, d M Y H:i:s \G\M\T'))
        ->withoutHeader(self::CACHE_TTL_HEADER)
        ->withoutHeader(self::CACHE_GENERATED_HEADER);
    }

    /**
     * Permanent client errors are worth caching briefly so a reader polling in
     * a loop does not hammer upstream. 408, 425 and 429 are transient and are
     * handled by the backoff marker instead.
     */
    private static function isPermanentClientError(int $code): bool
    {
        if ($code < 400 || $code > 499) {
            return false;
        }
        return in_array($code, [408, 425, 429], true) === false;
    }

    /**
     * @return list<string>
     */
    private static function parseIfNoneMatch(string $value): array
    {
        $candidates = [];
        $length = strlen($value);
        $i = 0;

        while ($i < $length) {
            while ($i < $length && ($value[$i] === ' ' || $value[$i] === "\t" || $value[$i] === ',')) {
                $i++;
            }
            if ($i >= $length) {
                break;
            }

            if ($value[$i] === '"') {
                $start = ++$i;
                while ($i < $length && $value[$i] !== '"') {
                    if ($value[$i] === '\\' && ($i + 1) < $length) {
                        $i++;
                    }
                    $i++;
                }
                $candidates[] = substr($value, $start, $i - $start);
                if ($i < $length) {
                    $i++;
                }
            } else {
                $start = $i;
                while ($i < $length && $value[$i] !== ',') {
                    $i++;
                }
                $candidates[] = trim(substr($value, $start, $i - $start));
            }
        }

        return $candidates;
    }

    private static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        $ifNoneMatch = trim($ifNoneMatch);
        if ($ifNoneMatch === '*') {
            return true;
        }

        $target = self::normalizeEtag($etag);

        foreach (self::parseIfNoneMatch($ifNoneMatch) as $candidate) {
            $candidate = self::normalizeEtag($candidate);
            if ($candidate !== '' && $candidate === $target) {
                return true;
            }
        }

        return false;
    }

    private static function normalizeEtag(string $etag): string
    {
        $etag = trim($etag);
        if (str_starts_with($etag, 'W/') === true || str_starts_with($etag, 'w/') === true) {
            $etag = substr($etag, 2);
        }
        return trim($etag, '"');
    }

    /**
     * @param array<string, string|null> $validators
     * @return array<string, string>
     */
    private static function createNotModifiedHeaders(array $validators, int $maxAge, int $age = 0): array
    {
        $staleWhileRevalidate = max(self::REGENERATION_LOCK_TTL, intdiv($maxAge, 4));
        $remaining = max(1, $maxAge - $age);
        $headers = self::addDateHeader([
            'vary' => 'Accept-Encoding',
            'cache-control' => sprintf('public, max-age=%d, stale-while-revalidate=%d', $maxAge, $staleWhileRevalidate),
            'expires' => gmdate('D, d M Y H:i:s \G\M\T', time() + $remaining),
        ]);
        if ($age > 0) {
            $headers['age'] = (string) $age;
        }
        foreach ($validators as $name => $value) {
            if (is_string($value) === true && $value !== '') {
                $headers[$name] = $value;
            }
        }
        return $headers;
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private static function addDateHeader(array $headers): array
    {
        if (isset($headers['date']) === false) {
            $headers['date'] = gmdate('D, d M Y H:i:s \G\M\T');
        }
        return $headers;
    }

    private static function toInt(mixed $value, int $default): int
    {
        if (is_int($value) === true) {
            return $value;
        }
        if (is_float($value) === true) {
            return (int) $value;
        }
        if (is_string($value) === true && is_numeric($value) === true) {
            return (int) $value;
        }
        return $default;
    }
}
