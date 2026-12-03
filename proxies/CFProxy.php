<?php

declare(strict_types=1);

namespace RSSBridge\Proxies;

final class CFProxy extends ProxyAbstract
{
    private const int DEFAULT_CONNECT_TIMEOUT = 5;
    private const int DEFAULT_REQUEST_TIMEOUT = 30;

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
    private bool $fallbackDirect = false;

    protected function initialize(): void
    {
        $proxyUrl = trim(self::toString($this->config['proxy_url'] ?? ''));
        if ($proxyUrl === '') {
            throw new \RuntimeException('CFProxy requires proxy_url (PROXY_PROFILE_CF_PROXY_URL), e.g. socks5h://warp:1080');
        }

        $scheme = strtolower(self::toString(parse_url($proxyUrl, PHP_URL_SCHEME)));
        if ($scheme === '') {
            $proxyUrl = 'socks5h://' . $proxyUrl;
            $scheme = 'socks5h';
        }

        $this->proxyType = match ($scheme) {
            'socks5', 'socks5h' => CURLPROXY_SOCKS5_HOSTNAME,
            'http', 'https' => CURLPROXY_HTTP,
            default => throw new \RuntimeException(sprintf(
                'CFProxy proxy_url scheme "%s" is not supported; use socks5h://, socks5://, http:// or https://',
                $scheme
            )),
        };

        if ($scheme === 'socks5') {
            $proxyUrl = 'socks5h://' . substr($proxyUrl, strlen('socks5://'));
        }

        $parsed = parse_url($proxyUrl);
        if ($parsed === false || isset($parsed['host']) === false || $parsed['host'] === '') {
            throw new \RuntimeException('CFProxy proxy_url must contain a host, e.g. socks5h://warp:1080');
        }

        $this->proxyUrl = $proxyUrl;
        $this->connectTimeout = max(1, self::toInt($this->config['connect_timeout'] ?? self::DEFAULT_CONNECT_TIMEOUT, self::DEFAULT_CONNECT_TIMEOUT));
        $this->requestTimeout = max(1, self::toInt($this->config['request_timeout'] ?? self::DEFAULT_REQUEST_TIMEOUT, self::DEFAULT_REQUEST_TIMEOUT));
        $this->fallbackDirect = self::toBool($this->config['fallback_direct'] ?? false, false);
        $this->timeout = $this->requestTimeout;

        $this->log('info', sprintf(
            'CFProxy initialized: proxy=%s, connect_timeout=%ds, request_timeout=%ds, fallback_direct=%s',
            $this->maskProxyUrl($this->proxyUrl),
            $this->connectTimeout,
            $this->requestTimeout,
            $this->fallbackDirect === true ? 'yes' : 'no'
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

        if ($this->fallbackDirect === false) {
            return getContents($url, $headers, $this->proxyCurlOptions($options));
        }

        try {
            return getContents($url, $headers, $this->proxyCurlOptions($options));
        } catch (\Throwable $e) {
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
        $proxyOptions = $this->applySizeLimit($this->proxyCurlOptions($options), $maxSize);

        if ($this->fallbackDirect === false) {
            $response = getContents($url, [], $proxyOptions, true);
        } else {
            try {
                $response = getContents($url, [], $proxyOptions, true);
            } catch (\Throwable $e) {
                $this->log('warning', sprintf('CFProxy binary fetch failed for %s (%s), falling back to direct connection', $url, $e->getMessage()));
                $response = getContents($url, [], $this->applySizeLimit($this->baseCurlOptions($options), $maxSize), true);
            }
        }

        $body = $response->getBody();
        if ($body === '') {
            throw new \RuntimeException(sprintf('Empty binary response for %s', $url));
        }

        if ($maxSize > 0 && strlen($body) > $maxSize) {
            throw new \RuntimeException(sprintf('Media size limit exceeded (%d bytes) for %s', $maxSize, $url));
        }

        $contentType = $response->getHeader('content-type');
        $type = is_string($contentType) === true && $contentType !== '' ? trim(explode(';', $contentType)[0]) : 'application/octet-stream';

        return ['body' => $body, 'type' => $type];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string> $headers
     * @return array<string, mixed>
     */
    protected function executeRequest(string $method, string $url, array $payload, array $headers): array
    {
        throw new \RuntimeException('CFProxy does not use executeRequest()');
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int, mixed>
     */
    private function baseCurlOptions(array $options): array
    {
        return [
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->requestTimeoutSeconds($options),
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int, mixed>
     */
    private function proxyCurlOptions(array $options): array
    {
        return $this->baseCurlOptions($options) + [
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

            $headers[] = is_string($key) === true ? $key . ': ' . $value : $value;
        }

        return $headers;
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
