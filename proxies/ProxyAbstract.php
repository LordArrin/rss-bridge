<?php

declare(strict_types=1);

namespace RSSBridge\Proxies;

use RSSBridge\Caches\CacheInterface;
use RSSBridge\Http\IpResolver;
use RSSBridge\Logger\Logger;

/**
 * Base class for all proxy implementations.
 *
 * Provides common functionality:
 * - Automatic caching with Stale-while-revalidate fallback
 * - Retry logic with exponential backoff
 * - Unified logging interface
 * - Response validation hooks
 * - Safe scalar coercion helpers for mixed config/option values
 * - Header normalization and cookie-channel merging (options 'cookies' + Cookie headers)
 */
abstract class ProxyAbstract implements ProxyInterface
{
    protected int $timeout = 180;
    protected int $maxRetries = 3;
    protected ?CacheInterface $cache = null;
    protected ?Logger $logger = null;

    private const int FLIGHT_LOCK_TTL = 120;
    private const int FLIGHT_WAIT_MS = 2000;
    private const int FLIGHT_POLL_MS = 100;

    private const int HEALTH_TIMEOUT_SECONDS = 5;
    private const int AVAILABILITY_TTL_OK = 3600;
    private const int AVAILABILITY_TTL_DOWN = 60;
    private const int STARTUP_STATUS_TTL = 604800;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(protected array $config = [])
    {
        global $container;
        if (isset($container['cache']) === true) {
            $this->cache = $container['cache'];
        }
        if (isset($container['logger']) === true) {
            $this->logger = $container['logger'];
        }
        $this->initialize();
    }

    protected function initialize(): void
    {
    }

    public function getName(): string
    {
        return 'AbstractProxy';
    }

    public function isAvailable(): bool
    {
        $checks = $this->availabilityChecks();
        if ($checks === []) {
            return true;
        }

        $cache = $this->cache;
        if ($cache === null) {
            return $this->runAvailabilityChecks($checks);
        }

        // Dead at startup = corpse: never probe or use it again this run.
        if ($cache->get($this->startupStatusKey()) === false) {
            return false;
        }

        $cached = $cache->get($this->availabilityCacheKey());
        if (is_bool($cached) === true) {
            return $cached;
        }

        return $this->probeAndCache($checks);
    }

    /**
     * Force a fresh availability probe (used when a feed hits a proxy
     * connection error). Respects the startup corpse gate.
     */
    public function refreshAvailability(): bool
    {
        $checks = $this->availabilityChecks();
        if ($checks === []) {
            return true;
        }

        $cache = $this->cache;
        if ($cache === null) {
            return $this->runAvailabilityChecks($checks);
        }

        if ($cache->get($this->startupStatusKey()) === false) {
            return false;
        }

        // Already known down within the TTL: let the TTL govern re-probe cadence
        // instead of hammering the probe on every failing request.
        if ($cache->get($this->availabilityCacheKey()) === false) {
            return false;
        }

        return $this->probeAndCache($checks);
    }

    /**
     * Whether this proxy passed its first (startup) probe. Tells a permanent
     * corpse apart from a live proxy that is temporarily down.
     */
    public function wasAvailableAtStartup(): bool
    {
        if ($this->cache === null) {
            return false;
        }
        return $this->cache->get($this->startupStatusKey()) === true;
    }

    /**
     * Throw a clear error when the proxy must not be used.
     */
    public function assertAvailable(): void
    {
        if ($this->isAvailable() === true) {
            return;
        }
        if ($this->wasAvailableAtStartup() === false) {
            throw new \ServerException(sprintf(
                "Proxy '%s' was not available at container startup and is disabled; check the proxy service and restart the container.",
                $this->getName()
            ), 502);
        }
        throw new \ServerException(sprintf("Proxy '%s' is temporarily unavailable.", $this->getName()), 502);
    }

    /**
     * Ordered availability checks composed from the shared probe helpers.
     * Override to select checks; empty list means "always available".
     *
     * @return list<callable(): bool>
     */
    protected function availabilityChecks(): array
    {
        return [];
    }

    /**
     * Shared container-health probe: GET $url, expect HTTP 200 + JSON {status:"ok"}.
     * Returns false and logs on any failure instead of throwing.
     */
    protected function probeContainerHealth(string $url): bool
    {
        try {
            $ch = curl_init($url);
            if ($ch === false) {
                return false;
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => self::HEALTH_TIMEOUT_SECONDS,
                CURLOPT_CONNECTTIMEOUT => self::HEALTH_TIMEOUT_SECONDS,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($response === false || $httpCode !== 200) {
                $this->log('warning', 'health probe failed (HTTP ' . $httpCode . ')');
                return false;
            }
            $decoded = json_decode((string) $response, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded) === false) {
                return false;
            }
            return ($decoded['status'] ?? '') === 'ok';
        } catch (\Throwable $e) {
            $this->log('warning', 'unavailable: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Shared TCP-connect "ping" probe: true when a TCP connection to host:port
     * is established within HEALTH_TIMEOUT_SECONDS. For transport-level proxies
     * (e.g. SOCKS5) that expose no HTTP health endpoint.
     */
    protected function probeTcpConnect(string $host, int $port): bool
    {
        if ($host === '' || $port <= 0) {
            return false;
        }
        $errno = 0;
        $errstr = '';
        $conn = @fsockopen($host, $port, $errno, $errstr, (float) self::HEALTH_TIMEOUT_SECONDS);
        if ($conn === false) {
            $this->log('warning', sprintf('ping probe failed for %s:%d: %s', $host, $port, $errstr));
            return false;
        }
        fclose($conn);
        return true;
    }

    /**
     * @param list<callable(): bool> $checks
     */
    private function runAvailabilityChecks(array $checks): bool
    {
        foreach ($checks as $check) {
            if ($check() === false) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param list<callable(): bool> $checks
     */
    private function probeAndCache(array $checks): bool
    {
        $available = $this->runAvailabilityChecks($checks);
        $cache = $this->cache;
        if ($cache !== null) {
            if ($cache->get($this->startupStatusKey()) === null) {
                $cache->set($this->startupStatusKey(), $available, self::STARTUP_STATUS_TTL);
                $this->log($available === true ? 'info' : 'warning', sprintf(
                    'startup status: %s',
                    $available === true ? 'available' : 'UNAVAILABLE (disabled until container restart)'
                ));
            }
            $previous = $cache->get($this->availabilityCacheKey());
            $ttl = $available === true ? self::AVAILABILITY_TTL_OK : self::AVAILABILITY_TTL_DOWN;
            $cache->set($this->availabilityCacheKey(), $available, $ttl);
            if ($previous === true && $available === false) {
                $this->log('warning', sprintf('became unavailable; re-probing every %ds', self::AVAILABILITY_TTL_DOWN));
            } elseif ($previous === false && $available === true) {
                $this->log('info', 'recovered');
            }
        }
        return $available;
    }

    private function availabilityCacheKey(): string
    {
        return 'proxy_avail_' . md5($this->getName() . '|' . serialize($this->config));
    }

    private function startupStatusKey(): string
    {
        return 'proxy_startup_' . md5($this->getName() . '|' . serialize($this->config));
    }

    /**
     * Safely coerces a mixed config/option value to int.
     * Accepts ints, numeric strings and floats; anything else yields $default.
     */
    protected static function toInt(mixed $value, int $default): int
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

    /**
     * Safely coerces a mixed config/option value to string.
     * Non-scalar values yield $default.
     */
    protected static function toString(mixed $value, string $default = ''): string
    {
        if (is_string($value) === true) {
            return $value;
        }
        if (is_int($value) === true || is_float($value) === true) {
            return (string) $value;
        }
        if (is_bool($value) === true) {
            return $value === true ? '1' : '';
        }
        return $default;
    }

    /**
     * Safely coerces a mixed config/option value to bool.
     */
    protected static function toBool(mixed $value, bool $default): bool
    {
        if (is_bool($value) === true) {
            return $value;
        }
        if (is_int($value) === true) {
            return $value !== 0;
        }
        if (is_string($value) === true) {
            $lower = strtolower(trim($value));
            if ($lower === '') {
                return $default;
            }
            return filter_var($lower, FILTER_VALIDATE_BOOLEAN);
        }
        return $default;
    }

    /**
     * @return list<string>
     */
    protected static function normalizeHeaders(mixed $rawHeaders): array
    {
        if (is_array($rawHeaders) === false) {
            return [];
        }

        $headers = [];
        foreach ($rawHeaders as $key => $value) {
            if (is_string($value) === false) {
                continue;
            }
            $value = self::sanitizeHeaderValue($value);

            if (is_string($key) === true) {
                if (self::isValidHeaderName($key) === true) {
                    $headers[] = $key . ': ' . $value;
                }
            } else {
                if (str_contains($value, ':') === false) {
                    continue;
                }
                $parts = explode(':', $value, 2);
                $name = trim($parts[0]);
                if (self::isValidHeaderName($name) === true) {
                    $headers[] = $name . ': ' . trim($parts[1]);
                }
            }
        }

        return $headers;
    }

    private static function isValidHeaderName(string $name): bool
    {
        return preg_match('/^[!#$%&\'*+.^_`|~0-9a-z-]+$/i', $name) === 1;
    }

    private static function sanitizeHeaderValue(string $value): string
    {
        return preg_replace('/[\x00\r\n]/', '', $value) ?? '';
    }

    private static function cookieDomainMatches(string $domain, string $host): bool
    {
        $domain = strtolower(ltrim($domain, '.'));
        if ($domain === '') {
            return true;
        }
        $host = strtolower($host);

        return $host === $domain || str_ends_with($host, '.' . $domain) === true;
    }

    /**
     * @return array<string, string>
     */
    private static function cookiePairsFromHeaders(mixed $rawHeaders): array
    {
        if (is_array($rawHeaders) === false) {
            return [];
        }

        $pairs = [];
        foreach ($rawHeaders as $key => $value) {
            if (is_string($value) === false) {
                continue;
            }
            $value = self::sanitizeHeaderValue($value);

            if (is_string($key) === true) {
                if (strtolower(trim($key)) !== 'cookie') {
                    continue;
                }
                $cookieValue = $value;
            } else {
                $parts = explode(':', $value, 2);
                if (count($parts) !== 2 || strtolower(trim($parts[0])) !== 'cookie') {
                    continue;
                }
                $cookieValue = $parts[1];
            }

            foreach (explode(';', $cookieValue) as $segment) {
                $segment = trim($segment);
                if ($segment === '') {
                    continue;
                }
                $eq = strpos($segment, '=');
                if ($eq === false) {
                    continue;
                }
                $name = trim(substr($segment, 0, $eq));
                $pairValue = trim(substr($segment, $eq + 1));
                if ($name === '') {
                    continue;
                }
                $pairs[$name] = $pairValue;
            }
        }

        return $pairs;
    }

    /**
     * @return array<string, string>
     */
    private static function cookiePairsForUrl(mixed $cookies, mixed $rawHeaders, string $url): array
    {
        $pairs = self::cookiePairsFromHeaders($rawHeaders);

        if (is_array($cookies) === true) {
            $host = self::toString(parse_url($url, PHP_URL_HOST));
            foreach ($cookies as $cookie) {
                if (is_array($cookie) === false) {
                    continue;
                }
                $name = self::toString($cookie['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $domain = self::toString($cookie['domain'] ?? '');
                if ($domain !== '' && self::cookieDomainMatches($domain, $host) === false) {
                    continue;
                }
                $pairs[$name] = self::sanitizeHeaderValue(self::toString($cookie['value'] ?? ''));
            }
        }

        return $pairs;
    }

    /**
     * @return list<string>
     */
    protected static function mergedCookieHeaders(mixed $rawHeaders, mixed $cookies, string $url): array
    {
        $headers = [];
        foreach (self::normalizeHeaders($rawHeaders) as $header) {
            $parts = explode(':', $header, 2);
            if (strtolower(trim($parts[0])) === 'cookie') {
                continue;
            }
            $headers[] = $header;
        }

        $pairs = self::cookiePairsForUrl($cookies, $rawHeaders, $url);
        if ($pairs !== []) {
            $segments = [];
            foreach ($pairs as $name => $value) {
                $segments[] = $name . '=' . $value;
            }
            $headers[] = 'Cookie: ' . implode('; ', $segments);
        }

        return $headers;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function mergedCookies(mixed $cookies, mixed $rawHeaders, string $url): array
    {
        $merged = [];
        $names = [];

        if (is_array($cookies) === true) {
            foreach ($cookies as $cookie) {
                if (is_array($cookie) === false) {
                    continue;
                }
                /** @var array<string, mixed> $cookie */
                $name = self::toString($cookie['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $merged[] = $cookie;
                $names[$name] = true;
            }
        }

        $host = self::toString(parse_url($url, PHP_URL_HOST));
        foreach (self::cookiePairsFromHeaders($rawHeaders) as $name => $value) {
            if (isset($names[$name]) === true) {
                continue;
            }
            $merged[] = ['name' => $name, 'value' => $value, 'domain' => $host, 'path' => '/'];
        }

        return $merged;
    }

    protected function isPrivateUrl(string $url): bool
    {
        $parsed = parse_url($url);
        if (is_array($parsed) === false || isset($parsed['host']) === false) {
            return true;
        }
        $host = strtolower($parsed['host']);
        if ($host === '') {
            return true;
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost') === true || str_ends_with($host, '.local') === true) {
            return true;
        }
        if (str_starts_with($host, '[') === true && str_ends_with($host, ']') === true) {
            $host = substr($host, 1, -1);
        }

        $resolver = IpResolver::fromEnvironment();
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $resolver->isBlocked($host);
        }

        $ips = $resolver->resolve($host);
        return array_any($ips, fn(string $ip): bool => $resolver->isBlocked($ip) === true);
    }

    /**
     * Gets HTML with automatic caching and Stale-while-revalidate fallback.
     *
     * When upstream request fails (timeout, HTTP error, exception), the last
     * successfully cached response is returned instead, preventing bridge failures.
     *
     * @param string $url     URL to fetch
     * @param array<string, mixed> $options Proxy-specific options (cache_ttl, use_cache, etc.)
     * @return string HTML content
     * @throws \RuntimeException If fetch fails and no stale data is available
     */
    public function getHtml(string $url, array $options = []): string
    {
        $cacheTtl = self::toInt($options['cache_ttl'] ?? 3600, 3600);
        $useCache = self::toBool($options['use_cache'] ?? true, true);
        $cache = $this->cache;
        $cacheKey = '';
        if ($useCache === true && $cache instanceof CacheInterface) {
            $cacheKey = $this->buildCacheKey($url, $options);
        }
        $lockAcquired = false;
        $stale = null;

        if ($useCache === true && $cache instanceof CacheInterface) {
            $cached = $cache->getWithStale($cacheKey);
            $stale = $cached['stale'];

            if (is_string($cached['fresh']) === true && $cached['fresh'] !== '') {
                $this->log('debug', sprintf('Cache hit (fresh) for %s', $url));
                return $cached['fresh'];
            }

            $lockTtl = max(self::FLIGHT_LOCK_TTL, $this->timeout + 30);
            if ($cache->acquireLock($cacheKey, $lockTtl) === true) {
                $lockAcquired = true;
            } else {
                $waited = $this->waitForFresh($cacheKey);
                if (is_string($waited) === true && $waited !== '') {
                    $this->log('debug', sprintf('Cache hit (fresh, waited) for %s', $url));
                    return $waited;
                }
            }
        }

        $this->log('info', sprintf('Fetching %s via %s', $url, $this->getName()));

        try {
            $html = $this->fetchHtml($url, $options);

            if ($this->validateResponse($html) === false) {
                throw new \RuntimeException(sprintf('Proxy returned invalid response for %s', $url));
            }

            if ($useCache === true && $cache instanceof CacheInterface && $cacheTtl > 0) {
                $cache->set($cacheKey, $html, $cacheTtl);
            }

            return $html;
        } catch (\Throwable $e) {
            if (is_string($stale) === true && $stale !== '') {
                $this->log('warning', sprintf(
                    'Returning stale cache for %s due to proxy error: %s',
                    $url,
                    $e->getMessage()
                ));
                return $stale;
            }

            throw $e;
        } finally {
            if ($lockAcquired === true && $cache instanceof CacheInterface) {
                $cache->releaseLock($cacheKey);
            }
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return array{body: string, type: string}
     * @throws \RuntimeException If fetch fails and no stale data is available
     */
    public function getBinary(string $url, array $options = []): array
    {
        $cacheTtl = self::toInt($options['cache_ttl'] ?? 86400, 86400);
        $useCache = self::toBool($options['use_cache'] ?? true, true);
        $cache = $this->cache;
        $cacheKey = '';
        if ($useCache === true && $cache instanceof CacheInterface) {
            $cacheKey = $this->buildCacheKey('binary_' . $url, $options);
        }
        $lockAcquired = false;
        $staleRaw = null;

        if ($useCache === true && $cache instanceof CacheInterface) {
            $cached = $cache->getWithStale($cacheKey);
            $staleRaw = $cached['stale'];

            $fresh = $this->normalizeBinaryPayload($cached['fresh']);
            if ($fresh !== null) {
                $this->log('debug', sprintf('Cache hit (fresh binary) for %s', $url));
                return $fresh;
            }

            $lockTtl = max(self::FLIGHT_LOCK_TTL, $this->timeout + 30);
            if ($cache->acquireLock($cacheKey, $lockTtl) === true) {
                $lockAcquired = true;
            } else {
                $waited = $this->normalizeBinaryPayload($this->waitForFresh($cacheKey));
                if ($waited !== null) {
                    $this->log('debug', sprintf('Cache hit (fresh binary, waited) for %s', $url));
                    return $waited;
                }
            }
        }

        $this->log('info', sprintf('Fetching binary %s via %s', $url, $this->getName()));

        try {
            $payload = $this->doFetchBinary($url, $options);

            if ($useCache === true && $cache instanceof CacheInterface && $cacheTtl > 0) {
                $cache->set($cacheKey, $this->encodeBinaryPayload($payload), $cacheTtl);
            }

            return $payload;
        } catch (\Throwable $e) {
            $stale = $this->normalizeBinaryPayload($staleRaw);
            if ($stale !== null) {
                $this->log('warning', sprintf(
                    'Returning stale binary cache for %s due to proxy error: %s',
                    $url,
                    $e->getMessage()
                ));
                return $stale;
            }

            throw $e;
        } finally {
            if ($lockAcquired === true && $cache instanceof CacheInterface) {
                $cache->releaseLock($cacheKey);
            }
        }
    }

    protected function waitForFresh(string $cacheKey): mixed
    {
        $cache = $this->cache;
        if ($cache instanceof CacheInterface === false) {
            return null;
        }

        $waited = 0;
        while ($waited < self::FLIGHT_WAIT_MS) {
            usleep(self::FLIGHT_POLL_MS * 1000);
            $waited += self::FLIGHT_POLL_MS;
            $entry = $cache->getWithStale($cacheKey);
            if ($entry['fresh'] !== null) {
                return $entry['fresh'];
            }
        }

        return null;
    }

    /**
     * Default binary fetcher - throws by default.
     * Child classes must override either doFetchBinary() or getBinary() directly.
     *
     * @param array<string, mixed> $options
     * @return array{body: string, type: string}
     */
    protected function doFetchBinary(string $url, array $options): array
    {
        throw new \RuntimeException(sprintf('Binary downloads not supported by %s', $this->getName()));
    }

    /**
     * Basic response validation.
     * Overridden in child classes for specific logic (e.g. Cloudflare check).
     */
    protected function validateResponse(string $response): bool
    {
        return $response !== '';
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function buildCacheKey(string $url, array $options): string
    {
        return 'proxy_' . md5($url . serialize($options));
    }

    /**
     * @param array{body: string, type: string} $payload
     * @return array{body: string, type: string, body_encoding: string}
     */
    protected function encodeBinaryPayload(array $payload): array
    {
        return [
            'body' => base64_encode($payload['body']),
            'type' => $payload['type'],
            'body_encoding' => 'base64',
        ];
    }

    /**
     * @return array{body: string, type: string}|null
     */
    protected function normalizeBinaryPayload(mixed $value): ?array
    {
        if (is_array($value) === false) {
            return null;
        }

        $body = $value['body'] ?? null;
        $type = $value['type'] ?? null;
        $encoding = $value['body_encoding'] ?? null;

        if (is_string($body) === false || is_string($type) === false || $encoding !== 'base64') {
            return null;
        }

        $decoded = base64_decode($body, true);
        if ($decoded === false) {
            return null;
        }

        return ['body' => $decoded, 'type' => $type];
    }

    /**
     * Logger
     *
     * @param array<string, mixed> $context
     */
    protected function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger instanceof Logger === false) {
            return;
        }

        $fullMessage = sprintf('[Proxy: %s] %s', $this->getName(), $message);

        match ($level) {
            'debug' => $this->logger->debug($fullMessage, $context),
            'info', 'notice' => $this->logger->info($fullMessage, $context),
            'warning' => $this->logger->warning($fullMessage, $context),
            'error', 'critical', 'alert', 'emergency' => $this->logger->error($fullMessage, $context),
            default => $this->logger->info($fullMessage, $context),
        };
    }

    /**
     * A general-purpose method for HTTP requests with retries and exponential backoff.
     * Used by child classes (e.g., FlareSolverrProxy) for API calls.
     *
     * @param array<string, mixed> $payload
     * @param array<int, string> $headers
     * @return array<string, mixed>
     */
    protected function request(string $method, string $url, array $payload = [], array $headers = []): array
    {
        $attempt = 0;
        $lastError = '';

        while ($attempt < $this->maxRetries) {
            try {
                return $this->executeRequest($method, $url, $payload, $headers);
            } catch (\Exception $e) {
                $lastError = $e->getMessage();
                $attempt++;
                if ($attempt < $this->maxRetries) {
                    sleep(2 ** ($attempt - 1));
                }
            }
        }

        throw new \RuntimeException(sprintf(
            'Proxy request failed after %d attempts: %s',
            $this->maxRetries,
            $lastError
        ));
    }

    /**
     * @param array<string, mixed> $options
     */
    abstract protected function fetchHtml(string $url, array $options): string;

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string> $headers
     * @return array<string, mixed>
     */
    abstract protected function executeRequest(string $method, string $url, array $payload, array $headers): array;
}
