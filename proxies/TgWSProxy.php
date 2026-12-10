<?php

declare(strict_types=1);

namespace RSSBridge\Proxies;

use RSSBridge\Caches\CacheInterface;
use RSSBridge\Http\FeedDeadline;

final class TgWSProxy extends ProxyAbstract
{
    private const int MAX_BUDGET_SECONDS = 45;

    private const int BINARY_LOCK_TTL = 150;
    private const int BINARY_FLIGHT_WAIT_MS = 2000;
    private const int BINARY_FLIGHT_POLL_MS = 100;

    private const int DEFAULT_LOW_SPEED_LIMIT = 16384;
    private const int DEFAULT_LOW_SPEED_TIME = 15;

    private const array NON_IDENTITY_OPTIONS = ['cache_ttl', 'use_cache', 'timeout', 'max_size'];

    private const int CURL_MAX_ERRNO = 98;

    private const int CURLE_PROXY = 97;

    private const array CONNECTION_ERRNOS = [
        \CURLE_COULDNT_CONNECT,
        \CURLE_OPERATION_TIMEDOUT,
        \CURLE_SSL_CONNECT_ERROR,
        \CURLE_RECV_ERROR,
        \CURLE_SEND_ERROR,
        \CURLE_GOT_NOTHING,
        \CURLE_PARTIAL_FILE,
        \CURLE_COULDNT_RESOLVE_PROXY,
        \CURLE_COULDNT_RESOLVE_HOST,
    ];

    private const array RETRYABLE_HTTP_CODES = [429, 500, 502, 503, 504];

    private const array RETRYABLE_SOCKS_REPLIES = [1, 4];

    private const array FATAL_ERROR_PATTERNS = [
        'no authentication method was acceptable',
        'user was rejected by the socks5 server',
        'socks5 reply has wrong version',
        'socks5 reply has wrong address type',
        'undocumented socks5 mode',
        'the destination hostname is too long',
        'excessive username length',
        'excessive password length',
        'size limit exceeded',
    ];

    private const array RETRYABLE_ERROR_PATTERNS = [
        'timeout',
        'timed out',
        'connection reset',
        'connection refused',
        'connection failed',
        'could not connect',
        'network is unreachable',
        'temporary failure',
        'operation timed out',
        'empty response',
        'socket',
        'eof',
        'ssl',
    ];

    private ?string $proxyUrl = null;

    private ?\CurlHandle $handle = null;

    protected function initialize(): void
    {
        $socksUrl = $this->config['socks_url'] ?? null;
        $this->proxyUrl = is_string($socksUrl) === true && $socksUrl !== '' ? $socksUrl : null;

        if ($this->proxyUrl !== null) {
            $scheme = strtolower(self::toString(parse_url($this->proxyUrl, PHP_URL_SCHEME)));
            if (in_array($scheme, ['socks5', 'socks5h'], true) === false) {
                $this->log('warning', sprintf(
                    'TgWSProxy socks_url scheme "%s" is not socks5/socks5h; SOCKS5 with remote DNS will be forced',
                    $scheme
                ));
            }
        }

        if (isset($this->config['connect_timeout']) === false) {
            $this->config['connect_timeout'] = 5;
        }
        if (isset($this->config['request_timeout']) === false) {
            $this->config['request_timeout'] = 20;
        }
        if (isset($this->config['retries']) === false) {
            $this->config['retries'] = 2;
        }
        if (isset($this->config['budget_seconds']) === false) {
            $this->config['budget_seconds'] = self::MAX_BUDGET_SECONDS;
        }
        $this->config['fallback_direct'] = self::toBool($this->config['fallback_direct'] ?? true, true);

        $this->log('info', sprintf(
            'TgWSProxy initialized: proxy=%s, connect_timeout=%ds, request_timeout=%ds, retries=%d, budget=%ds, fallback_direct=%s',
            $this->maskProxyUrl($this->proxyUrl),
            self::toInt($this->config['connect_timeout'], 5),
            self::toInt($this->config['request_timeout'], 20),
            self::toInt($this->config['retries'], 2),
            self::toInt($this->config['budget_seconds'], self::MAX_BUDGET_SECONDS),
            $this->config['fallback_direct'] === true ? 'yes' : 'no'
        ));
    }

    public function getName(): string
    {
        return 'TgWS (SOCKS5)';
    }

    public function isAvailable(): bool
    {
        return $this->proxyUrl !== null && $this->proxyUrl !== '';
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function buildCacheKey(string $url, array $options): string
    {
        foreach (self::NON_IDENTITY_OPTIONS as $name) {
            unset($options[$name]);
        }
        return 'proxy_' . md5($url . serialize($options));
    }

    private function applyFeedDeadline(float $deadline): float
    {
        if (FeedDeadline::started() === true) {
            $requestStart = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
            $anchor = (is_float($requestStart) === true || is_int($requestStart) === true) ? (float) $requestStart : microtime(true);
            $hardUntil = $anchor + FeedDeadline::hardBudgetSeconds();
            return min($deadline, $hardUntil);
        }
        return $deadline;
    }

    private function maskProxyUrl(?string $url): string
    {
        if ($url === null) {
            return 'null';
        }

        $parsed = parse_url($url);

        if ($parsed === false || isset($parsed['host']) === false) {
            return '***';
        }

        $masked = ($parsed['scheme'] ?? 'socks5') . '://';

        if (isset($parsed['user']) === true) {
            $masked .= '***:***@';
        }

        $masked .= $parsed['host'];

        if (isset($parsed['port']) === true) {
            $masked .= ':' . $parsed['port'];
        }

        return $masked;
    }

    private function normalizeUrl(string $url): string
    {
        $parsed = parse_url($url);
        if ($parsed === false) {
            return $url;
        }

        $scheme = strtolower($parsed['scheme'] ?? 'https');

        if ($scheme === 'http') {
            $parsed['scheme'] = 'https';
            if (isset($parsed['port']) === true && $parsed['port'] === 80) {
                unset($parsed['port']);
            }
            return $this->buildUrl($parsed);
        }

        return $url;
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private function buildUrl(array $parsed): string
    {
        $url = self::toString($parsed['scheme'] ?? 'https', 'https') . '://';

        $user = self::toString($parsed['user'] ?? '');
        if ($user !== '') {
            $url .= $user;
            $pass = self::toString($parsed['pass'] ?? '');
            if ($pass !== '') {
                $url .= ':' . $pass;
            }
            $url .= '@';
        }

        $url .= self::toString($parsed['host'] ?? '');

        $port = self::toInt($parsed['port'] ?? 0, 0);
        if ($port > 0) {
            $url .= ':' . $port;
        }

        $path = self::toString($parsed['path'] ?? '/');
        $url .= $path !== '' ? $path : '/';

        $query = self::toString($parsed['query'] ?? '');
        if ($query !== '') {
            $url .= '?' . $query;
        }

        $fragment = self::toString($parsed['fragment'] ?? '');
        if ($fragment !== '') {
            $url .= '#' . $fragment;
        }

        return $url;
    }

    private function assertPort443(string $url): void
    {
        $parsed = parse_url($url);
        if ($parsed === false) {
            return;
        }

        $scheme = strtolower($parsed['scheme'] ?? 'https');
        $port = $parsed['port'] ?? ($scheme === 'https' ? 443 : 80);

        if ($port !== 443) {
            throw new \RuntimeException(sprintf(
                'TgWSProxy only supports port 443 (got %d for %s). URL will be automatically upgraded to HTTPS if possible.',
                $port,
                $url
            ));
        }
    }

    private function getHandle(): \CurlHandle
    {
        if ($this->handle === null) {
            $handle = curl_init();

            if ($handle === false) {
                throwServerException('Failed to initialize cURL handle');
            }

            $this->handle = $handle;
        }

        return $this->handle;
    }

    private function discardHandle(): void
    {
        $this->handle = null;
    }

    private function resetHandle(): \CurlHandle
    {
        $ch = $this->getHandle();
        curl_reset($ch);
        $this->setupBaseOptions($ch);
        return $ch;
    }

    private function setupBaseOptions(\CurlHandle $ch): void
    {
        $baseOptions = [
            CURLOPT_PROXYTYPE        => CURLPROXY_SOCKS5_HOSTNAME,
            CURLOPT_HTTP_VERSION     => CURL_HTTP_VERSION_1_1,
            CURLOPT_FRESH_CONNECT    => false,
            CURLOPT_FORBID_REUSE     => false,
            CURLOPT_TCP_KEEPALIVE    => 1,
            CURLOPT_TCP_KEEPIDLE     => 60,
            CURLOPT_TCP_KEEPINTVL    => 30,
            CURLOPT_ENCODING         => '',
            CURLOPT_FOLLOWLOCATION   => true,
            CURLOPT_MAXREDIRS        => 5,
            CURLOPT_PROTOCOLS_STR    => 'http,https',
            CURLOPT_REDIR_PROTOCOLS_STR => 'http,https',
            CURLOPT_SSL_VERIFYPEER   => true,
            CURLOPT_SSL_VERIFYHOST   => 2,
            CURLOPT_NOSIGNAL         => true,
            CURLOPT_DNS_CACHE_TIMEOUT => 120,
        ];

        if ($this->proxyUrl !== null && $this->proxyUrl !== '') {
            $baseOptions[CURLOPT_PROXY] = $this->proxyUrl;
        }

        curl_setopt_array($ch, $baseOptions);
    }

    /**
     * @param list<string> $headers
     */
    private function applyRequestOptions(
        \CurlHandle $ch,
        string $url,
        int $connectTimeout,
        int $requestTimeout,
        array $headers
    ): void {
        $this->setupBaseOptions($ch);
        assert($url !== '');

        $options = [
            CURLOPT_URL            => $url,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT        => $requestTimeout,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => false,
            CURLOPT_HTTPGET        => true,
            CURLOPT_HTTPHEADER     => $headers,
        ];

        curl_setopt_array($ch, $options);
    }

    /**
     * Effective decoded-body limit in bytes.
     *
     * HTTP_MAX_FILESIZE is expressed in MiB - the exact convention getContents()
     * uses ((int) $value * 2 ** 20). It is the framework-wide ceiling; a per-request
     * max_size (bytes) only tightens it. When neither is set the limit is null
     * (unlimited), matching getContents() behaviour.
     */
    private function resolveBodyLimit(int $maxSize): ?int
    {
        $raw = getenv('HTTP_MAX_FILESIZE');
        $httpBytes = null;
        if ($raw !== false && $raw !== '' && (int) $raw > 0) {
            $httpBytes = (int) $raw * 2 ** 20;
        }

        if ($maxSize > 0) {
            return $httpBytes !== null ? min($maxSize, $httpBytes) : $maxSize;
        }

        return $httpBytes;
    }

    /**
     * Install a decoded-body size guard mirroring CurlHttpClient: a write callback
     * counts DECODED bytes (CURLOPT_ENCODING='' decodes transparently) and aborts
     * the moment the limit is crossed, so a decompression bomb cannot balloon in
     * memory. MAXFILESIZE_LARGE + XFERINFOFUNCTION give a cheap pre-decode exit on
     * the compressed stream. The header callback resets the body buffer on every
     * HTTP status line so that, with FOLLOWLOCATION, only the final response body
     * is kept (intermediate redirect bodies are discarded).
     */
    private function installBodyLimit(\CurlHandle $ch, ?int $limit, string &$buffer, bool &$tripped, string &$headers): void
    {
        $buffer = '';
        $tripped = false;
        $headers = '';

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $header) use (&$buffer, &$headers): int {
            if (preg_match('#^HTTP/#', $header) === 1) {
                $buffer = '';
            }
            $headers .= $header;
            return strlen($header);
        });
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, string $data) use (&$buffer, &$tripped, $limit): int {
            $buffer .= $data;
            if ($limit !== null && strlen($buffer) > $limit) {
                $tripped = true;
                return 0;
            }
            return strlen($data);
        });

        if ($limit !== null) {
            curl_setopt($ch, CURLOPT_MAXFILESIZE_LARGE, $limit);
            curl_setopt($ch, CURLOPT_NOPROGRESS, false);
            curl_setopt($ch, CURLOPT_XFERINFOFUNCTION, static function ($ch, $downloadSize, $downloaded, $uploadSize, $uploaded) use ($limit): int {
                return $downloaded > $limit ? 1 : 0;
            });
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function directFallback(string $url, array $options): string
    {
        $fallbackOptions = array_merge($options, ['use_cache' => false]);
        return (new DirectProxy($this->config))->getHtml($url, $fallbackOptions);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{body: string, type: string}
     */
    private function directBinaryFallback(string $url, array $options): array
    {
        $maxSize = self::toInt($options['max_size'] ?? 0, 0);

        $curlOptions = [];
        if ($maxSize > 0) {
            $curlOptions[CURLOPT_MAXFILESIZE] = $maxSize;
            $curlOptions[CURLOPT_NOPROGRESS] = false;
            $curlOptions[CURLOPT_XFERINFOFUNCTION] = static function ($ch, $downloadSize, $downloaded, $uploadSize, $uploaded) use ($maxSize): int {
                return $downloaded > $maxSize ? 1 : 0;
            };
        }

        $response = getContents($url, [], $curlOptions, true);
        $body = $response->getBody();

        if ($body === '') {
            throwServerException('Empty response body from direct fallback');
        }

        if ($maxSize > 0 && strlen($body) > $maxSize) {
            throwServerException(sprintf('Media size limit exceeded (%d bytes)', $maxSize));
        }

        $headers = $response->getHeaders();
        $contentType = $headers['content-type'][0] ?? 'application/octet-stream';
        $type = trim(explode(';', $contentType)[0]);

        return ['body' => $body, 'type' => $type];
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function fetchHtml(string $url, array $options): string
    {
        $url = $this->normalizeUrl($url);

        try {
            $this->assertPort443($url);
        } catch (\RuntimeException $e) {
            $this->log('warning', $e->getMessage());
            if (($this->config['fallback_direct'] ?? false) === true) {
                $this->log('info', sprintf('Falling back to direct connection for %s', $url));
                return $this->directFallback($url, $options);
            }
            throw $e;
        }

        $headers = $this->normalizeHeaders($options['headers'] ?? []);
        $limit = $this->resolveBodyLimit(0);

        $connectTimeout = self::toInt($this->config['connect_timeout'] ?? 5, 5);
        $requestTimeout = self::toInt($this->config['request_timeout'] ?? 20, 20);
        $maxRetries = self::toInt($this->config['retries'] ?? 2, 2);
        $budget = min(
            max(1, self::toInt($this->config['budget_seconds'] ?? self::MAX_BUDGET_SECONDS, self::MAX_BUDGET_SECONDS)),
            self::MAX_BUDGET_SECONDS
        );
        $deadline = $this->applyFeedDeadline(microtime(true) + $budget);

        $lastException = null;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 1.0) {
                $this->log('warning', sprintf(
                    'TgWSProxy budget (%ds) exhausted for %s after %d attempt(s)',
                    $budget,
                    $url,
                    $attempt - 1
                ));
                break;
            }

            try {
                $ch = $this->resetHandle();

                if ($attempt > 1) {
                    $baseDelay = min($attempt * 500000, 1500000);
                    $jitter = mt_rand(-100000, 100000);
                    $delayUs = max(200000, $baseDelay + $jitter);
                    $delayUs = min($delayUs, (int) (($remaining - 1.0) * 1000000));

                    $this->log('warning', sprintf(
                        'TgWSProxy retry %d/%d for %s (delay: %dms)',
                        $attempt,
                        $maxRetries,
                        $url,
                        (int) ($delayUs / 1000)
                    ));
                    usleep($delayUs);
                    $remaining = $deadline - microtime(true);
                }

                $effConnect = max(1, min($connectTimeout, (int) floor($remaining)));
                $effRequest = max(1, min($requestTimeout, (int) floor($remaining)));

                $this->applyRequestOptions($ch, $url, $effConnect, $effRequest, $headers);

                $buffer = '';
                $tripped = false;
                $responseHeaders = '';
                $this->installBodyLimit($ch, $limit, $buffer, $tripped, $responseHeaders);

                $execResult = curl_exec($ch);

                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                $curlErrno = curl_errno($ch);

                if ($tripped === true || $curlErrno === \CURLE_ABORTED_BY_CALLBACK || $curlErrno === \CURLE_FILESIZE_EXCEEDED) {
                    throwServerException(sprintf('Response size limit exceeded (%d bytes) for %s', $limit ?? 0, $url));
                }

                if ($execResult !== true || $curlErrno !== 0) {
                    throw new \RuntimeException(sprintf(
                        'cURL error %d: %s (HTTP %d)',
                        $curlErrno,
                        $curlError,
                        $httpCode
                    ), $curlErrno);
                }

                if ($httpCode >= 400) {
                    throw new \RuntimeException(sprintf('HTTP %d for %s', $httpCode, $url));
                }

                $html = $buffer;
                if ($html === '') {
                    throw new \RuntimeException('Empty response');
                }

                $this->log('debug', sprintf(
                    'TgWSProxy got %d bytes for %s [attempt %d, HTTP %d]',
                    strlen($html),
                    $url,
                    $attempt,
                    $httpCode
                ));

                return $html;
            } catch (\Throwable $e) {
                $lastException = $e;
                $isRetryable = $this->isRetryableThrowable($e);

                $this->log('warning', sprintf(
                    'TgWSProxy attempt %d/%d failed for %s: %s (retryable: %s)',
                    $attempt,
                    $maxRetries,
                    $url,
                    $e->getMessage(),
                    $isRetryable === true ? 'yes' : 'no'
                ));

                if ($isRetryable === false || $attempt >= $maxRetries) {
                    break;
                }

                if ($this->isConnectionThrowable($e) === true) {
                    $this->discardHandle();
                }
            }
        }

        if (($this->config['fallback_direct'] ?? false) === true && $lastException !== null && $this->shouldFallbackToDirect($lastException) === true) {
            $this->log('warning', sprintf(
                'All proxy attempts failed for %s, falling back to direct connection',
                $url
            ));
            try {
                return $this->directFallback($url, $options);
            } catch (\Throwable $e) {
                $this->log('error', sprintf('Direct fallback also failed: %s', $e->getMessage()));
            }
        }

        throwServerException(sprintf(
            'TgWS request failed for %s after %d attempts: %s',
            $url,
            $maxRetries,
            $lastException instanceof \Throwable ? $lastException->getMessage() : 'Unknown error'
        ));
    }

    /**
     * @param array<string, mixed> $options
     * @return array{body: string, type: string}
     */
    public function getBinary(string $url, array $options = []): array
    {
        $url = $this->normalizeUrl($url);

        try {
            $this->assertPort443($url);
        } catch (\RuntimeException $e) {
            $this->log('warning', $e->getMessage());
            if (($this->config['fallback_direct'] ?? false) === true) {
                $this->log('info', sprintf('Falling back to direct connection for binary %s', $url));
                return $this->directBinaryFallback($url, $options);
            }
            throw $e;
        }

        $cacheTtl = self::toInt($options['cache_ttl'] ?? 604800, 604800);
        $useCache = self::toBool($options['use_cache'] ?? true, true);
        $cache = $this->cache;
        $cacheKey = '';
        $lockAcquired = false;

        /** @var array{fresh: mixed, stale: mixed} $cached */
        $cached = ['fresh' => null, 'stale' => null];

        if ($useCache === true && $cache instanceof CacheInterface) {
            $cacheKey = $this->buildCacheKey('binary_' . $url, $options);
            $cached = $cache->getWithStale($cacheKey);

            $fresh = $this->normalizeBinaryPayload($cached['fresh']);
            if ($fresh !== null) {
                $this->log('debug', sprintf('Cache hit (fresh binary) for %s', $url));
                return $fresh;
            }

            if ($cache->acquireLock($cacheKey, self::BINARY_LOCK_TTL) === true) {
                $lockAcquired = true;
            } else {
                $waited = $this->waitForFreshBinary($cacheKey);
                if ($waited !== null) {
                    $this->log('debug', sprintf('Cache hit (fresh binary, waited) for %s', $url));
                    return $waited;
                }
            }
        }

        $this->log('info', sprintf('Fetching binary %s via %s', $url, $this->getName()));

        try {
            $payload = $this->doFetchBinaryInternal($url, $options);

            if ($useCache === true && $cache instanceof CacheInterface && $cacheTtl > 0) {
                $cache->set($cacheKey, $this->encodeBinaryPayload($payload), $cacheTtl);
            }

            return $payload;
        } catch (\Throwable $e) {
            if ($useCache === true && $cache instanceof CacheInterface) {
                $stale = $this->normalizeBinaryPayload($cached['stale']);
                if ($stale !== null) {
                    $this->log('warning', sprintf(
                        'Returning stale binary cache for %s due to proxy error: %s',
                        $url,
                        $e->getMessage()
                    ));
                    return $stale;
                }
            }

            throw $e;
        } finally {
            if ($lockAcquired === true && $cache instanceof CacheInterface) {
                $cache->releaseLock($cacheKey);
            }
        }
    }

    /**
     * @return array{body: string, type: string}|null
     */
    private function waitForFreshBinary(string $cacheKey): ?array
    {
        $cache = $this->cache;
        if ($cache instanceof CacheInterface === false) {
            return null;
        }

        $waited = 0;
        while ($waited < self::BINARY_FLIGHT_WAIT_MS) {
            usleep(self::BINARY_FLIGHT_POLL_MS * 1000);
            $waited += self::BINARY_FLIGHT_POLL_MS;
            $entry = $cache->getWithStale($cacheKey);
            $fresh = $this->normalizeBinaryPayload($entry['fresh']);
            if ($fresh !== null) {
                return $fresh;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{body: string, type: string}
     */
    private function doFetchBinaryInternal(string $url, array $options): array
    {
        $connectTimeout = self::toInt($this->config['connect_timeout'] ?? 5, 5);
        $maxRetries = self::toInt($this->config['retries'] ?? 2, 2);
        $budget = min(
            max(1, self::toInt($this->config['budget_seconds'] ?? self::MAX_BUDGET_SECONDS, self::MAX_BUDGET_SECONDS)),
            self::MAX_BUDGET_SECONDS
        );
        $deadline = $this->applyFeedDeadline(microtime(true) + $budget);

        $maxSize = self::toInt($options['max_size'] ?? 0, 0);
        $limit = $this->resolveBodyLimit($maxSize);
        $headers = $this->normalizeHeaders($options['headers'] ?? []);
        $lowSpeedLimit = self::toInt($this->config['low_speed_limit'] ?? self::DEFAULT_LOW_SPEED_LIMIT, self::DEFAULT_LOW_SPEED_LIMIT);
        $lowSpeedTime = self::toInt($this->config['low_speed_time'] ?? self::DEFAULT_LOW_SPEED_TIME, self::DEFAULT_LOW_SPEED_TIME);

        $lastException = null;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 1.0) {
                $this->log('warning', sprintf(
                    'TgWSProxy binary budget (%ds) exhausted for %s after %d attempt(s)',
                    $budget,
                    $url,
                    $attempt - 1
                ));
                break;
            }

            try {
                $ch = $this->resetHandle();

                $effConnect = max(1, min($connectTimeout, (int) floor($remaining)));
                $effRequest = max(1, (int) floor($remaining));

                assert($url !== '');
                $curlOptions = [
                    CURLOPT_URL            => $url,
                    CURLOPT_CONNECTTIMEOUT => $effConnect,
                    CURLOPT_TIMEOUT        => $effRequest,
                    CURLOPT_HEADER         => false,
                    CURLOPT_HTTPGET        => true,
                    CURLOPT_HTTPHEADER     => $headers,
                    CURLOPT_LOW_SPEED_LIMIT => $lowSpeedLimit,
                    CURLOPT_LOW_SPEED_TIME => $lowSpeedTime,
                ];

                curl_setopt_array($ch, $curlOptions);

                $buffer = '';
                $tripped = false;
                $responseHeaders = '';
                $this->installBodyLimit($ch, $limit, $buffer, $tripped, $responseHeaders);

                if ($attempt > 1) {
                    $baseDelay = min($attempt * 500000, 1500000);
                    $jitter = mt_rand(-100000, 100000);
                    $delayUs = max(200000, $baseDelay + $jitter);
                    $delayUs = min($delayUs, (int) (($remaining - 1.0) * 1000000));

                    $this->log('warning', sprintf(
                        'TgWSProxy binary retry %d/%d for %s (delay: %dms)',
                        $attempt,
                        $maxRetries,
                        $url,
                        (int) ($delayUs / 1000)
                    ));
                    usleep($delayUs);
                }

                $execResult = curl_exec($ch);

                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                $curlErrno = curl_errno($ch);

                if ($tripped === true || $curlErrno === \CURLE_ABORTED_BY_CALLBACK || $curlErrno === \CURLE_FILESIZE_EXCEEDED) {
                    throwServerException(sprintf('Media size limit exceeded (%d bytes) for %s', $limit ?? 0, $url));
                }

                if ($execResult !== true || $curlErrno !== 0) {
                    throw new \RuntimeException(sprintf(
                        'cURL error %d: %s (HTTP %d)',
                        $curlErrno,
                        $curlError,
                        $httpCode
                    ), $curlErrno);
                }

                if ($httpCode >= 400) {
                    throw new \RuntimeException(sprintf('HTTP %d for %s', $httpCode, $url));
                }

                $body = $buffer;
                if ($body === '') {
                    throw new \RuntimeException('Empty response');
                }

                $contentType = 'application/octet-stream';
                if (preg_match('/content-type:\s*([^\r\n]+)/i', $responseHeaders, $matches) === 1) {
                    $contentType = trim(explode(';', $matches[1])[0]);
                }

                $this->log('debug', sprintf(
                    'TgWSProxy got %d bytes (%s) for %s [attempt %d, HTTP %d]',
                    strlen($body),
                    $contentType,
                    $url,
                    $attempt,
                    $httpCode
                ));

                return ['body' => $body, 'type' => $contentType];
            } catch (\Throwable $e) {
                $lastException = $e;
                $isRetryable = $this->isRetryableThrowable($e);

                $this->log('warning', sprintf(
                    'TgWSProxy binary attempt %d/%d failed for %s: %s (retryable: %s)',
                    $attempt,
                    $maxRetries,
                    $url,
                    $e->getMessage(),
                    $isRetryable === true ? 'yes' : 'no'
                ));

                if ($isRetryable === false || $attempt >= $maxRetries) {
                    break;
                }

                if ($this->isConnectionThrowable($e) === true) {
                    $this->discardHandle();
                }
            }
        }

        if (($this->config['fallback_direct'] ?? false) === true && $lastException !== null && $this->shouldFallbackToDirect($lastException) === true) {
            $this->log('warning', sprintf(
                'All proxy attempts failed for binary %s, falling back to direct connection',
                $url
            ));
            try {
                return $this->directBinaryFallback($url, $options);
            } catch (\Throwable $e) {
                $this->log('error', sprintf('Direct fallback also failed: %s', $e->getMessage()));
            }
        }

        throwServerException(sprintf(
            'TgWS binary fetch failed for %s after %d attempts: %s',
            $url,
            $maxRetries,
            $lastException instanceof \Throwable ? $lastException->getMessage() : 'Unknown error'
        ));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string> $headers
     * @return array<string, mixed>
     */
    protected function executeRequest(string $method, string $url, array $payload, array $headers): array
    {
        throwServerException('TgWSProxy does not use executeRequest()');
    }

    /**
     * Fallback to direct only when the proxy/tunnel itself failed to deliver a
     * response (transport cURL error or a non-fatal SOCKS5 proxy error). A target
     * HTTP answer (4xx/5xx), a size-limit abort or a fatal proxy-config error must
     * not trigger a fallback - direct would be pointless or leak the real IP.
     */
    private function shouldFallbackToDirect(\Throwable $e): bool
    {
        $message = strtolower($e->getMessage());

        foreach (self::FATAL_ERROR_PATTERNS as $pattern) {
            if (str_contains($message, $pattern) === true) {
                return false;
            }
        }

        $errno = $e->getCode();

        if ($errno === self::CURLE_PROXY) {
            return true;
        }

        if ($errno > 0 && $errno <= self::CURL_MAX_ERRNO) {
            return in_array($errno, self::CONNECTION_ERRNOS, true) === true;
        }

        if (preg_match('/curl error (\d+)/', $message, $m) === 1) {
            return in_array((int) $m[1], self::CONNECTION_ERRNOS, true) === true;
        }

        return false;
    }

    private function isRetryableThrowable(\Throwable $e): bool
    {
        $errorMsg = strtolower($e->getMessage());

        foreach (self::FATAL_ERROR_PATTERNS as $pattern) {
            if (str_contains($errorMsg, $pattern) === true) {
                return false;
            }
        }

        if (str_contains($errorMsg, 'certificate') === true || str_contains($errorMsg, 'ssl cert') === true) {
            return false;
        }

        $errno = $e->getCode();

        if ($errno === self::CURLE_PROXY) {
            return $this->isRetryableProxyError($errorMsg);
        }

        if ($errno > 0 && $errno <= self::CURL_MAX_ERRNO) {
            return in_array($errno, self::CONNECTION_ERRNOS, true) === true;
        }

        if (preg_match('/http (\d{3})/', $errorMsg, $m) === 1) {
            return in_array((int) $m[1], self::RETRYABLE_HTTP_CODES, true) === true;
        }

        foreach (self::RETRYABLE_ERROR_PATTERNS as $pattern) {
            if (str_contains($errorMsg, $pattern) === true) {
                return true;
            }
        }

        return false;
    }

    private function isRetryableProxyError(string $message): bool
    {
        if (
            str_contains($message, 'no authentication method was acceptable') === true
            || str_contains($message, 'user was rejected by the socks5 server') === true
        ) {
            return false;
        }

        if (preg_match('/socks5 connection to .*\((\d+)\)/', $message, $m) === 1) {
            return in_array((int) $m[1], self::RETRYABLE_SOCKS_REPLIES, true) === true;
        }

        return true;
    }

    private function isConnectionThrowable(\Throwable $e): bool
    {
        $errno = $e->getCode();
        if ($errno > 0 && $errno <= self::CURL_MAX_ERRNO) {
            return in_array($errno, self::CONNECTION_ERRNOS, true) === true;
        }

        $errorMsgLower = strtolower($e->getMessage());

        foreach (self::CONNECTION_ERRNOS as $code) {
            if (str_contains($errorMsgLower, 'curl error ' . $code) === true) {
                return true;
            }
        }

        foreach (['connection reset', 'connection refused', 'could not connect', 'timed out'] as $pattern) {
            if (str_contains($errorMsgLower, $pattern) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function normalizeHeaders(mixed $rawHeaders): array
    {
        if (is_array($rawHeaders) === false) {
            return [];
        }

        $headers = [];
        foreach ($rawHeaders as $key => $value) {
            if (is_string($value) === false) {
                continue;
            }
            $value = $this->sanitizeHeaderValue($value);

            if (is_string($key) === true) {
                if ($this->isValidHeaderName($key) === true) {
                    $headers[] = $key . ': ' . $value;
                }
            } else {
                if (str_contains($value, ':') === false) {
                    continue;
                }
                $parts = explode(':', $value, 2);
                $name = trim($parts[0]);
                if ($this->isValidHeaderName($name) === true) {
                    $headers[] = $name . ': ' . trim($parts[1]);
                }
            }
        }

        return $headers;
    }

    private function isValidHeaderName(string $name): bool
    {
        return preg_match('/^[!#$%&\'*+.^_`|~0-9a-z-]+$/i', $name) === 1;
    }

    private function sanitizeHeaderValue(string $value): string
    {
        return preg_replace('/[\x00\r\n]/', '', $value) ?? '';
    }
}
