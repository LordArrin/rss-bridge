<?php

declare(strict_types=1);

namespace RSSBridge\Proxies;

/**
 * Default proxy - a thin pass-through to getContents() (curl-impersonate).
 *
 * All HTTP semantics (SSRF vetting, redirects with credential stripping,
 * retries, HTTP_MAX_FILESIZE, upstream caching) live in the framework's
 * HttpClient; caching, single-flight and stale fallback live in ProxyAbstract.
 * This class only translates proxy options into getContents() arguments and
 * must NOT re-wrap exceptions: the fork's status mapping (4xx passthrough,
 * 408/504 -> 504, 5xx -> 502) depends on HttpException reaching
 * getProtectedContents() unchanged.
 */
final class DirectProxy extends ProxyAbstract
{
    public function getName(): string
    {
        return 'Direct (curl-impersonate)';
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function fetchHtml(string $url, array $options): string
    {
        $headers = self::mergedCookieHeaders($options['headers'] ?? [], $options['cookies'] ?? [], $url);

        return getContents($url, $headers, $this->curlOptions($options));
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
        $headers = self::mergedCookieHeaders($options['headers'] ?? [], $options['cookies'] ?? [], $url);
        $response = getContents($url, $headers, $this->curlOptions($options), true);
        $body = $response->getBody();

        if ($body === '') {
            throwServerException(sprintf('Empty binary response for %s', $url));
        }

        // HttpClient caps the transfer at HTTP_MAX_FILESIZE (and re-forces its
        // own guard over any caller CURLOPT_MAXFILESIZE), so max_size is the
        // caller's tighter per-request limit, enforced here before caching.
        $maxSize = self::toInt($options['max_size'] ?? 0, 0);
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
     * Translates proxy options into curl options for getContents().
     *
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
