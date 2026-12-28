<?php

declare(strict_types=1);

namespace RSSBridge\Proxies;

/**
 * Default proxy - a thin pass-through to getContents() (curl-impersonate).
 *
 * HTTP semantics (SSRF vetting, redirects with credential stripping, retries,
 * HTTP_MAX_FILESIZE, upstream caching) belong to the framework's HttpClient;
 * caching, single-flight and stale fallback belong to ProxyAbstract. This class
 * adds nothing on top and must NOT re-wrap exceptions: the fork's status mapping
 * (4xx passthrough, 408/504 -> 504, 5xx -> 502) depends on HttpException reaching
 * getProtectedContents() unchanged.
 */
final class DirectProxy extends ProxyAbstract
{
    private const array NON_IDENTITY_OPTIONS = ['cache_ttl', 'use_cache', 'timeout', 'max_size'];

    public function getName(): string
    {
        return 'Direct (curl-impersonate)';
    }

    public function isAvailable(): bool
    {
        return true;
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

    /**
     * @param array<string, mixed> $options
     */
    protected function fetchHtml(string $url, array $options): string
    {
        $headers = self::mergedCookieHeaders($options['headers'] ?? [], $options['cookies'] ?? [], $url);

        try {
            return getContents($url, $headers, $this->curlOptions($options));
        } catch (\CloudFlareException $e) {
            // Keep the exception type intact (502 + stale-first), only add the hint.
            $this->log('warning', sprintf(
                'Direct fetch of %s hit a Cloudflare challenge; a browser-based proxy profile (FlareSolverr/Trawl) is required',
                $url
            ));
            throw $e;
        }
    }

    /**
     * Binary hook - ProxyAbstract::getBinary() wraps this with caching,
     * single-flight and stale fallback, so do not override getBinary() itself.
     *
     * @param array<string, mixed> $options
     * @return array{body: string, type: string}
     */
    protected function doFetchBinary(string $url, array $options = []): array
    {
        $maxSize = self::toInt($options['max_size'] ?? 0, 0);
        $curlOptions = $this->curlOptions($options);
        $headers = self::mergedCookieHeaders($options['headers'] ?? [], $options['cookies'] ?? [], $url);

        if ($maxSize > 0) {
            $curlOptions[CURLOPT_MAXFILESIZE] = $maxSize;
            $curlOptions[CURLOPT_NOPROGRESS] = false;
            $curlOptions[CURLOPT_XFERINFOFUNCTION] = (static fn(\CurlHandle $ch, int $downloadSize, int $downloaded, int $uploadSize, int $uploaded): int => $downloaded > $maxSize ? 1 : 0);
        }

        $response = getContents($url, $headers, $curlOptions, true);
        $body = $response->getBody();

        if ($body === '') {
            throwServerException(sprintf('Empty binary response for %s', $url));
        }

        // The HttpClient re-forces its own HTTP_MAX_FILESIZE guard after merging
        // caller options, so max_size is enforced here as well.
        if ($maxSize > 0 && strlen($body) > $maxSize) {
            throwServerException(sprintf('Media size limit exceeded (%d bytes) for %s', $maxSize, $url));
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
        throwServerException('DirectProxy does not use executeRequest()');
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int, mixed>
     */
    private function curlOptions(array $options): array
    {
        $curlOptions = [];

        $timeoutMs = self::toInt($options['timeout'] ?? 0, 0);
        if ($timeoutMs > 0) {
            // CURLOPT_TIMEOUT = 0 means "no timeout" in libcurl - a sub-second
            // option must never turn into an unbounded request.
            $curlOptions[CURLOPT_TIMEOUT] = max(1, intdiv($timeoutMs, 1000));
        }

        $postData = $options['post_data'] ?? null;
        if (is_string($postData) === true && $postData !== '') {
            $curlOptions[CURLOPT_POST] = true;
            $curlOptions[CURLOPT_POSTFIELDS] = $postData;
        }

        return $curlOptions;
    }
}
