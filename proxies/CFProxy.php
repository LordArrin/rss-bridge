<?php

declare(strict_types=1);

namespace RSSBridge\Proxies;

use RSSBridge\Http\Response;

final class CFProxy extends ProxyAbstract
{
    private const int DEFAULT_CONNECT_TIMEOUT = 5;
    private const int DEFAULT_REQUEST_TIMEOUT = 30;
    private const int DEFAULT_RETRIES = 2;
    private const int MAX_BUDGET_SECONDS = 45;
    private const int DEFAULT_LOW_SPEED_LIMIT = 16384;
    private const int DEFAULT_LOW_SPEED_TIME = 15;
    private const int CURLE_HTTP2 = 16;
    private const int CURLE_HTTP2_STREAM = 92;
    private const int CURLE_PROXY = 97;

    private const array RETRYABLE_CURL_ERRNOS = [
        \CURLE_COULDNT_RESOLVE_PROXY,
        \CURLE_COULDNT_RESOLVE_HOST,
        \CURLE_COULDNT_CONNECT,
        \CURLE_PARTIAL_FILE,
        \CURLE_OPERATION_TIMEDOUT,
        \CURLE_SSL_CONNECT_ERROR,
        \CURLE_GOT_NOTHING,
        \CURLE_SEND_ERROR,
        \CURLE_RECV_ERROR,
        self::CURLE_HTTP2,
        self::CURLE_HTTP2_STREAM,
        self::CURLE_PROXY,
    ];

    private const array RETRYABLE_HTTP_CODES = [429, 500, 502, 503, 504];

    private const array FATAL_PROXY_PATTERNS = [
        'no authentication method was acceptable',
        'user was rejected by the socks5 server',
        'socks5 reply has wrong version',
        'socks5 reply has wrong address type',
        'undocumented socks5 mode',
        'the destination hostname is too long',
        'excessive username length',
        'excessive password length',
    ];

    private const array NON_IDENTITY_OPTIONS = ['cache_ttl', 'use_cache', 'timeout', 'max_size'];

    private const array CHALLENGE_MARKERS = [
        '<title>just a moment',
        '<title>checking your browser',
        '<title>attention required! | cloudflare',
        '<title>ddos-guard',
        'cf-browser-verification',
        'window._cf_chl_opt',
        'id="challenge-form"',
        'id="cf-challenge-running"',
    ];

    private string $proxyUrl = '';
    private int $proxyType = CURLPROXY_SOCKS5_HOSTNAME;
    private int $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT;
    private int $requestTimeout = self::DEFAULT_REQUEST_TIMEOUT;
    private int $lowSpeedLimit = self::DEFAULT_LOW_SPEED_LIMIT;
    private int $lowSpeedTime = self::DEFAULT_LOW_SPEED_TIME;

    private bool $fallbackDirect = false;

    protected function initialize(): void
    {
        $proxyUrl = trim(self::toString($this->config['proxy_url'] ?? ''));
        if ($proxyUrl === '') {
            throwServerException('CFProxy requires proxy_url (PROXY_PROFILE_CF_PROXY_URL), e.g. socks5h://warp:1080');
        }

        $scheme = strtolower(self::toString(parse_url($proxyUrl, PHP_URL_SCHEME)));
        if ($scheme === '') {
            $proxyUrl = 'socks5h://' . $proxyUrl;
            $scheme = 'socks5h';
        }

        $this->proxyType = match ($scheme) {
            'socks5', 'socks5h' => CURLPROXY_SOCKS5_HOSTNAME,
            'http' => CURLPROXY_HTTP,
            'https' => CURLPROXY_HTTPS,
            default => throwServerException(sprintf(
                'CFProxy proxy_url scheme "%s" is not supported; use socks5h://, socks5://, http:// or https://',
                $scheme
            )),
        };

        if ($scheme === 'socks5') {
            $proxyUrl = 'socks5h://' . substr($proxyUrl, strlen('socks5://'));
        }

        $parsed = parse_url($proxyUrl);
        if ($parsed === false || isset($parsed['host']) === false || $parsed['host'] === '') {
            throwServerException('CFProxy proxy_url must contain a host, e.g. socks5h://warp:1080');
        }

        $this->proxyUrl = $proxyUrl;
        $this->connectTimeout = max(1, self::toInt($this->config['connect_timeout'] ?? self::DEFAULT_CONNECT_TIMEOUT, self::DEFAULT_CONNECT_TIMEOUT));
        $this->requestTimeout = max(1, self::toInt($this->config['request_timeout'] ?? self::DEFAULT_REQUEST_TIMEOUT, self::DEFAULT_REQUEST_TIMEOUT));
        $this->fallbackDirect = self::toBool($this->config['fallback_direct'] ?? false, false);
        $this->lowSpeedLimit = max(0, self::toInt($this->config['low_speed_limit'] ?? self::DEFAULT_LOW_SPEED_LIMIT, self::DEFAULT_LOW_SPEED_LIMIT));
        $this->lowSpeedTime = max(1, self::toInt($this->config['low_speed_time'] ?? self::DEFAULT_LOW_SPEED_TIME, self::DEFAULT_LOW_SPEED_TIME));
        $this->timeout = $this->requestTimeout;

        $this->log('info', sprintf(
            'CFProxy initialized: proxy=%s, connect_timeout=%ds, request_timeout=%ds, fallback_direct=%s, low_speed=%dB/%ds',
            $this->maskProxyUrl($this->proxyUrl),
            $this->connectTimeout,
            $this->requestTimeout,
            $this->fallbackDirect === true ? 'yes' : 'no',
            $this->lowSpeedLimit,
            $this->lowSpeedTime
        ));
    }

    public function getName(): string
    {
        return 'CF (Cloudflare WARP)';
    }

    public function isAvailable(): bool
    {
        return $this->proxyUrl !== '';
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

    protected function validateResponse(string $response): bool
    {
        if ($response === '') {
            return false;
        }

        foreach (self::CHALLENGE_MARKERS as $marker) {
            if (stripos($response, $marker) !== false) {
                $this->log('warning', 'Cloudflare challenge detected: ' . $marker);
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function fetchHtml(string $url, array $options): string
    {
        $headers = $this->normalizeHeaders($options['headers'] ?? []);

        try {
            return getContents($url, $headers, $this->proxyCurlOptions($options));
        } catch (\Throwable $e) {
            if ($this->fallbackDirect === false || $this->shouldFallbackToDirect($e) === false) {
                throw $e;
            }
            $this->log('warning', sprintf('CFProxy fetch failed for %s (%s), falling back to direct connection', $url, $e->getMessage()));
            return getContents($url, $headers, $this->baseCurlOptions($options));
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return array{body: string, type: string}
     */
    protected function doFetchBinary(string $url, array $options = []): array
    {
        $maxSize = self::toInt($options['max_size'] ?? 0, 0);
        $maxRetries = max(1, self::toInt($this->config['retries'] ?? self::DEFAULT_RETRIES, self::DEFAULT_RETRIES));
        $budget = min(max(1, self::toInt($this->config['budget_seconds'] ?? self::MAX_BUDGET_SECONDS, self::MAX_BUDGET_SECONDS)), self::MAX_BUDGET_SECONDS);
        $deadline = microtime(true) + $budget;
        $lastException = null;

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 1.0) {
                $this->log('warning', sprintf('CFProxy binary budget (%ds) exhausted for %s after %d attempt(s)', $budget, $url, $attempt - 1));
                break;
            }

            if ($attempt > 1) {
                $delayUs = max(200000, min($attempt * 500000, 1500000) + mt_rand(-100000, 100000));
                $delayUs = min($delayUs, (int) (($remaining - 1.0) * 1000000));
                if ($delayUs > 0) {
                    usleep($delayUs);
                }
                $remaining = $deadline - microtime(true);
                if ($remaining <= 1.0) {
                    $this->log('warning', sprintf('CFProxy binary budget (%ds) exhausted for %s after %d attempt(s)', $budget, $url, $attempt - 1));
                    break;
                }
            }

            try {
                $proxyOptions = $this->applySizeLimit($this->proxyCurlOptions($options, $remaining), $maxSize);
                $response = getContents($url, [], $proxyOptions, true);
                return $this->buildBinaryPayload($response, $url, $maxSize);
            } catch (\Throwable $e) {
                $lastException = $e;
                $retryable = $this->isRetryableBinaryFailure($e);
                $this->log('warning', sprintf(
                    'CFProxy binary attempt %d/%d failed for %s: %s (retryable: %s)',
                    $attempt,
                    $maxRetries,
                    $url,
                    $e->getMessage(),
                    $retryable === true ? 'yes' : 'no'
                ));
                if ($retryable === false || $attempt >= $maxRetries) {
                    break;
                }
            }
        }

        if ($this->fallbackDirect === true && $lastException !== null && $this->shouldFallbackToDirect($lastException) === true) {
            $this->log('warning', sprintf('CFProxy proxy attempts failed for %s, falling back to direct connection', $url));
            $directOptions = $this->applySizeLimit($this->baseCurlOptions($options), $maxSize);
            $response = getContents($url, [], $directOptions, true);
            return $this->buildBinaryPayload($response, $url, $maxSize);
        }

        if ($lastException !== null) {
            throw $lastException;
        }

        throwServerException(sprintf('CFProxy binary fetch failed for %s', $url));
    }

    /**
     * Decide whether a failure warrants a direct (non-proxy) retry.
     *
     * Only a transport-level cURL failure means the proxy/tunnel itself did not
     * deliver a response - for the default socks5h:// mode SOCKS5 handshake and
     * tunnel errors surface as cURL errnos, not HTTP codes. A target HTTP answer
     * (4xx/5xx) is the origin's reply and would be identical over a direct
     * connection, so it must not trigger a fallback. SSRF blocks, size limits,
     * Cloudflare challenges and permanent proxy-config errors are excluded too:
     * falling back would either be pointless or leak the real IP past WARP.
     */
    private function shouldFallbackToDirect(\Throwable $e): bool
    {
        if ($e instanceof \CloudFlareException) {
            return false;
        }

        $message = $e->getMessage();
        $lower = strtolower($message);

        foreach (self::FATAL_PROXY_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern) === true) {
                return false;
            }
        }

        if (str_contains($message, 'SSRF') === true) {
            return false;
        }
        if (str_contains($message, 'Media size limit exceeded') === true) {
            return false;
        }
        if (str_contains($message, 'HTTP_MAX_FILESIZE') === true) {
            return false;
        }
        if (str_contains($message, 'no time left within the request deadline') === true) {
            return false;
        }

        if (preg_match('/cURL error (\d+)/', $message, $m) === 1) {
            return in_array((int) $m[1], self::RETRYABLE_CURL_ERRNOS, true) === true;
        }

        return false;
    }

    /**
     * @return array{body: string, type: string}
     */
    private function buildBinaryPayload(Response $response, string $url, int $maxSize): array
    {
        $body = $response->getBody();
        if ($body === '') {
            throwServerException(sprintf('Empty binary response for %s', $url));
        }

        if ($maxSize > 0 && strlen($body) > $maxSize) {
            throwServerException(sprintf('Media size limit exceeded (%d bytes) for %s', $maxSize, $url));
        }

        $contentType = $response->getHeader('content-type');
        $type = is_string($contentType) === true && $contentType !== '' ? trim(explode(';', $contentType)[0]) : 'application/octet-stream';

        return ['body' => $body, 'type' => $type];
    }

    private function isRetryableBinaryFailure(\Throwable $e): bool
    {
        if ($e instanceof \CloudFlareException) {
            return false;
        }

        $message = $e->getMessage();
        $lower = strtolower($message);

        foreach (self::FATAL_PROXY_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern) === true) {
                return false;
            }
        }

        if (str_contains($message, 'no time left within the request deadline') === true) {
            return false;
        }

        if (str_contains($message, 'SSRF') === true) {
            return false;
        }

        if (str_contains($message, 'Media size limit exceeded') === true) {
            return false;
        }

        if (str_contains($lower, 'empty binary response') === true) {
            return true;
        }

        if (preg_match('/cURL error (\d+)/', $message, $m) === 1) {
            return in_array((int) $m[1], self::RETRYABLE_CURL_ERRNOS, true) === true;
        }

        if ($e instanceof \HttpException) {
            return in_array($e->getCode(), self::RETRYABLE_HTTP_CODES, true) === true;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string> $headers
     * @return array<string, mixed>
     */
    protected function executeRequest(string $method, string $url, array $payload, array $headers): array
    {
        throwServerException('CFProxy does not use executeRequest()');
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int, mixed>
     */
    private function baseCurlOptions(array $options, ?float $remaining = null): array
    {
        $timeout = $this->requestTimeoutSeconds($options);
        if ($remaining !== null) {
            $timeout = max(1, min($timeout, (int) floor($remaining)));
        }

        return [
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_LOW_SPEED_LIMIT => $this->lowSpeedLimit,
            CURLOPT_LOW_SPEED_TIME => $this->lowSpeedTime,
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int, mixed>
     */
    private function proxyCurlOptions(array $options, ?float $remaining = null): array
    {
        return $this->baseCurlOptions($options, $remaining) + [
            CURLOPT_PROXY => $this->proxyUrl,
            CURLOPT_PROXYTYPE => $this->proxyType,
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function requestTimeoutSeconds(array $options): int
    {
        $timeoutMs = self::toInt($options['timeout'] ?? 0, 0);

        return $timeoutMs > 0 ? max(1, intdiv($timeoutMs, 1000)) : $this->requestTimeout;
    }

    /**
     * @param array<int, mixed> $curlOptions
     * @return array<int, mixed>
     */
    private function applySizeLimit(array $curlOptions, int $maxSize): array
    {
        if ($maxSize > 0) {
            $curlOptions[CURLOPT_MAXFILESIZE] = $maxSize;
            $curlOptions[CURLOPT_NOPROGRESS] = false;
            $curlOptions[CURLOPT_XFERINFOFUNCTION] = static function ($ch, $downloadSize, $downloaded, $uploadSize, $uploaded) use ($maxSize): int {
                return $downloaded > $maxSize ? 1 : 0;
            };
        }

        return $curlOptions;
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

    private function maskProxyUrl(string $url): string
    {
        $parsed = parse_url($url);
        if ($parsed === false || isset($parsed['host']) === false) {
            return '***';
        }

        $masked = ($parsed['scheme'] ?? 'socks5h') . '://';
        if (isset($parsed['user']) === true) {
            $masked .= '***:***@';
        }

        $masked .= $parsed['host'];
        if (isset($parsed['port']) === true) {
            $masked .= ':' . $parsed['port'];
        }

        return $masked;
    }
}
