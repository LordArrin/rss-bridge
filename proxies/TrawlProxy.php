<?php

declare(strict_types=1);

namespace RSSBridge\Proxies;

final class TrawlProxy extends ProxyAbstract
{
    private const int CURL_TIMEOUT_HEADROOM = 30;
    private const string SESSION_FLAG_PREFIX = 'trawl_session_created_';
    private const int SESSION_FLAG_TTL = 1800;

    private const string SESSION_ID_PATTERN = '/^(?!\.{1,2}$)[a-zA-Z0-9._-]{1,128}$/';

    private const int MIN_TIMEOUT_MS = 1000;
    private const int MAX_TIMEOUT_MS = 600000;

    private const int MAX_REDIRECTS = 5;

    private const int BUSY_MAX_RETRIES = 3;
    private const int BUSY_RETRY_DELAY_SECONDS = 3;

    private const int HEALTH_TIMEOUT_SECONDS = 5;

    private string $apiUrl = '';
    private int $maxTimeoutMs = 180000;
    private bool $useForwardProxy = false;
    private string $forwardProxyHost = 'localhost';
    private int $forwardProxyPort = 8192;
    private ?string $configuredCaFile = null;
    private bool $allowPrivateTargets = false;
    private bool $insecureForwardProxy = false;

    protected function initialize(): void
    {
        $this->apiUrl = rtrim(self::toString($this->config['url'] ?? ''), '/');
        $this->maxTimeoutMs = max(
            self::MIN_TIMEOUT_MS,
            min(
                self::MAX_TIMEOUT_MS,
                self::toInt($this->config['timeout'] ?? 180000, 180000)
            )
        );
        $this->timeout = intdiv($this->maxTimeoutMs, 1000) + self::CURL_TIMEOUT_HEADROOM;
        $this->useForwardProxy = self::toBool($this->config['use_forward_proxy'] ?? false, false);
        $this->forwardProxyPort = self::toInt($this->config['forward_proxy_port'] ?? 8192, 8192);
        $this->allowPrivateTargets = self::toBool($this->config['allow_private_targets'] ?? false, false);
        $this->insecureForwardProxy = self::toBool($this->config['insecure_forward_proxy'] ?? false, false);

        $parsed = parse_url($this->apiUrl);
        $this->forwardProxyHost = is_array($parsed) === true && isset($parsed['host']) === true ? $parsed['host'] : 'localhost';

        $caFile = self::toString($this->config['forward_proxy_ca_file'] ?? '');
        $this->configuredCaFile = $caFile !== '' ? $caFile : null;

        if ($this->useForwardProxy === true) {
            $this->log('info', 'Trawl forward proxy enabled: ' . $this->forwardProxyHost . ':' . $this->forwardProxyPort);
        }
    }

    public function getName(): string
    {
        return 'Trawl';
    }

    public function isAvailable(): bool
    {
        if ($this->apiUrl === '') {
            return false;
        }

        try {
            $response = $this->healthProbe($this->apiUrl . '/health');
            return ($response['status'] ?? '') === 'ok';
        } catch (\Exception $e) {
            $this->log('warning', 'Trawl unavailable: ' . $e->getMessage());
            return false;
        }
    }

    protected function validateResponse(string $response): bool
    {
        if ($response === '' || strlen($response) < 100) {
            $this->log('warning', 'Response too short or empty');
            return false;
        }

        $errorMarkers = [
            'Access denied',
            'Forbidden',
            '403 Forbidden',
            '404 Not Found',
            '500 Internal Server Error',
            '502 Bad Gateway',
            '503 Service Unavailable',
            '504 Gateway Timeout',
        ];

        foreach ($errorMarkers as $marker) {
            if (stripos($response, '<title>' . $marker) !== false) {
                $this->log('warning', 'Error page detected: ' . $marker);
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
        $this->assertPublicUrl($url);

        $sessionId = $options['session_id'] ?? null;
        $sessionId = is_string($sessionId) === true && $sessionId !== '' ? $sessionId : null;
        if ($sessionId !== null && $this->validateSessionId($sessionId) === false) {
            throwClientException('Invalid Trawl session_id format: must match ^[a-zA-Z0-9._-]{1,128}$ and not be . or ..');
        }

        $payload = $this->buildScrapePayload($url, $options, $sessionId);
        $response = $this->executeScrape($payload, $sessionId);

        $statusCode = self::toInt($response['statusCode'] ?? 200, 200);
        if ($statusCode >= 400) {
            throwServerException(sprintf('Trawl fetched %s but the target returned HTTP %d', $url, $statusCode));
        }

        $responseCookies = $response['cookies'] ?? [];
        $cookiesCount = is_array($responseCookies) === true ? count($responseCookies) : 0;

        $this->log('info', 'Trawl scrape completed', [
            'url' => $response['url'] ?? $url,
            'tier' => $response['tier'] ?? null,
            'total_ms' => $response['totalMs'] ?? null,
            'cookies_count' => $cookiesCount,
            'session_cached' => self::toBool($response['sessionCached'] ?? false, false),
            'request_id' => $response['requestId'] ?? null,
        ]);

        $html = $response['html'] ?? null;
        if (is_string($html) === false) {
            $encoded = json_encode($response);
            $responseDump = is_string($encoded) === true ? substr($encoded, 0, 500) : '';
            throwServerException('Trawl did not return HTML content. Response: ' . $responseDump);
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{body: string, type: string}
     */
    public function getBinary(string $url, array $options = []): array
    {
        $this->log('info', 'Fetching binary ' . $url . ' via Trawl');

        if ($this->useForwardProxy === false) {
            throwServerException('Trawl binary fetch requires the forward proxy: set PROXY_PROFILE_TRAWL_USE_FORWARD_PROXY=true and MITM_ENABLED=true on the Trawl server');
        }

        $this->assertPublicUrl($url);
        return $this->getBinaryViaForwardProxy($url, $options);
    }

    /**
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
                if ($this->isRetryableError($e) === false) {
                    throw $e;
                }
                $attempt++;
                if ($attempt < $this->maxRetries) {
                    sleep($this->retryDelaySeconds($e, $attempt));
                }
            }
        }

        throwServerException(sprintf('Proxy request failed after %d attempts: %s', $this->maxRetries, $lastError));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<int, string> $headers
     * @return array<string, mixed>
     */
    protected function executeRequest(string $method, string $url, array $payload, array $headers): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throwServerException('Failed to initialize cURL');
        }

        $curlOptions = [
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_TIMEOUT => $this->curlTimeoutSeconds($payload),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];

        if ($method === 'POST') {
            $curlOptions[CURLOPT_POST] = true;
            $curlOptions[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
        }

        curl_setopt_array($ch, $curlOptions);

        // The API response carries the whole page HTML inside JSON, so it needs the
        // same decoded-body ceiling as a direct fetch.
        $limit = $this->resolveBodyLimit(0);
        $buffer = '';
        $tripped = false;
        $responseHeaders = '';
        $this->installBodyLimit($ch, $limit, $buffer, $tripped, $responseHeaders);

        $execResult = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        $curlErrno = curl_errno($ch);

        if ($tripped === true || $curlErrno === \CURLE_ABORTED_BY_CALLBACK || $curlErrno === \CURLE_FILESIZE_EXCEEDED) {
            throwServerException(sprintf('Trawl response size limit exceeded (%d bytes) for %s', $limit ?? 0, $url));
        }

        if ($execResult !== true || $curlErrno !== 0) {
            $this->log('error', 'Trawl request failed', ['url' => $url, 'error' => $error]);
            throwServerException('Trawl request failed: ' . ($error !== '' ? $error : 'no response'));
        }

        $body = $buffer;
        $result = null;

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded) === true) {
                $result = $decoded;
            }
        } catch (\JsonException) {
            $result = null;
        }

        if ($result === null) {
            $this->log('error', 'Invalid JSON response from Trawl', ['http_code' => $httpCode, 'response' => substr($body, 0, 500)]);
            throwServerException(sprintf('Trawl returned invalid JSON (HTTP %d): %s', $httpCode, substr($body, 0, 200)));
        }

        /** @var array<string, mixed> $result */

        if ($httpCode !== 200 && $httpCode !== 201) {
            $apiMessage = $this->extractErrorMessage($result);
            $this->log('error', 'Trawl API error', ['http_code' => $httpCode, 'message' => $apiMessage, 'timings' => $result['timings'] ?? []]);

            if ($httpCode === 429) {
                throwRateLimitException('Trawl API error (HTTP 429): ' . $apiMessage, 60);
            }
            if ($httpCode === 503) {
                throwServiceUnavailableException('Trawl API error (HTTP 503): ' . $apiMessage, 60);
            }
            throwServerException(sprintf('Trawl API error (HTTP %d): %s', $httpCode, $apiMessage));
        }

        $errorField = $result['error'] ?? null;
        if (is_string($errorField) === true && $errorField !== '') {
            throwServerException('Trawl API error: ' . $errorField);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function buildScrapePayload(string $url, array $options, ?string $sessionId): array
    {
        $maxTier = max(1, min(4, self::toInt($options['max_tier'] ?? 4, 4)));

        $cookies = $this->normalizeCookies($options['cookies'] ?? null, $url);
        if ($sessionId !== null || $cookies !== []) {
            $maxTier = max(3, $maxTier);
        }

        $requestedTimeout = self::toInt($options['timeout'] ?? $this->maxTimeoutMs, $this->maxTimeoutMs);
        $clampedTimeout = max(self::MIN_TIMEOUT_MS, min(self::MAX_TIMEOUT_MS, $requestedTimeout));

        $solveEmbedded = self::toBool($options['solve_embedded_captchas'] ?? false, false);

        $payload = [
            'url' => $url,
            'maxTimeout' => $clampedTimeout,
            'maxTier' => $maxTier,
            'solveEmbeddedCaptchas' => $solveEmbedded,
        ];

        if ($cookies !== []) {
            $payload['cookies'] = $cookies;
        }

        $headers = $this->normalizeApiHeaders($options['headers'] ?? null);
        if ($headers !== []) {
            $payload['headers'] = $headers;
        }

        if ($sessionId !== null) {
            $payload['sessionId'] = $sessionId;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function executeScrape(array $payload, ?string $sessionId): array
    {
        if ($sessionId !== null) {
            $this->ensureSession($sessionId);
        }

        $lastException = null;
        for ($attempt = 0; $attempt <= self::BUSY_MAX_RETRIES; $attempt++) {
            try {
                return $this->request('POST', $this->apiUrl . '/scrape', $payload);
            } catch (\ServerException $e) {
                $lastException = $e;
                $message = $e->getMessage();

                if ($sessionId !== null && (str_contains($message, '(HTTP 404)') === true || str_contains($message, '(HTTP 410)') === true)) {
                    $this->log('warning', 'Trawl session expired, recreating and retrying: ' . $message);
                    if ($this->cache !== null) {
                        $this->cache->delete(self::SESSION_FLAG_PREFIX . md5($sessionId));
                    }
                    $this->ensureSession($sessionId);
                    continue;
                }

                if ($sessionId !== null && $this->isSessionBusyError($message) === true && $attempt < self::BUSY_MAX_RETRIES) {
                    sleep(self::BUSY_RETRY_DELAY_SECONDS);
                    continue;
                }

                throw $e;
            }
        }

        throw $lastException ?? throwServerException('Trawl scrape failed');
    }

    private function ensureSession(string $sessionId): void
    {
        $cacheKey = self::SESSION_FLAG_PREFIX . md5($sessionId);
        if ($this->cache !== null && $this->cache->get($cacheKey) !== null) {
            return;
        }

        try {
            $this->request('POST', $this->apiUrl . '/sessions', ['id' => $sessionId]);
        } catch (\ServerException $e) {
            $message = $e->getMessage();
            if (str_contains($message, '(HTTP 409)') === true && $this->isSessionBusyError($message) === false) {
                // already exists - fall through
            } else {
                throw $e;
            }
        }

        if ($this->cache !== null) {
            $this->cache->set($cacheKey, time(), self::SESSION_FLAG_TTL);
        }
    }

    private function isRetryableError(\Exception $e): bool
    {
        if ($e instanceof \JsonException) {
            return false;
        }
        if ($e instanceof \RateLimitException || $e instanceof \ServiceUnavailableException) {
            return true;
        }

        $message = $e->getMessage();
        if (str_contains($message, 'size limit exceeded') === true) {
            return false;
        }
        if (str_contains($message, '(HTTP 4') === true) {
            return false;
        }
        if (stripos($message, 'All tiers exhausted') !== false) {
            return false;
        }
        if ($this->isSessionBusyError($message) === true) {
            return false;
        }

        return true;
    }

    private function isSessionBusyError(string $message): bool
    {
        return stripos($message, 'Session is busy') !== false;
    }

    private function retryDelaySeconds(\Exception $e, int $attempt): int
    {
        if ($e instanceof \RateLimitException || $e instanceof \ServiceUnavailableException) {
            return 5 * $attempt;
        }

        return (int) (2 ** ($attempt - 1));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function curlTimeoutSeconds(array $payload): int
    {
        if (isset($payload['maxTimeout']) === true) {
            $ms = max(self::MIN_TIMEOUT_MS, min(self::MAX_TIMEOUT_MS, self::toInt($payload['maxTimeout'], $this->maxTimeoutMs)));
            return intdiv($ms, 1000) + self::CURL_TIMEOUT_HEADROOM;
        }

        return $this->timeout;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function extractErrorMessage(array $result): string
    {
        $error = $result['error'] ?? null;
        if (is_string($error) === true && $error !== '') {
            return $error;
        }

        $message = $result['message'] ?? null;
        if (is_string($message) === true && $message !== '') {
            return $message;
        }

        return 'Unknown error';
    }

    /**
     * @return array<string, string>
     */
    private function normalizeApiHeaders(mixed $headers): array
    {
        if (is_array($headers) === false) {
            return [];
        }

        $normalized = [];
        foreach ($headers as $key => $value) {
            $valueStr = self::toString($value);
            if ($valueStr === '') {
                continue;
            }
            $valueStr = $this->sanitizeHeaderValue($valueStr);

            if (is_string($key) === true) {
                $name = trim($key);
                $headerValue = $valueStr;
            } else {
                if (str_contains($valueStr, ':') === false) {
                    continue;
                }
                $parts = explode(':', $valueStr, 2);
                $name = trim($parts[0]);
                $headerValue = trim($parts[1]);
            }

            if ($name === '' || $headerValue === '') {
                continue;
            }
            if ($this->isValidHeaderName($name) === false) {
                continue;
            }

            $lower = strtolower($name);
            if (in_array($lower, ['authorization', 'cookie', 'proxy-authorization', 'user-agent', 'host', 'content-length'], true) === true) {
                continue;
            }
            if (str_starts_with($lower, 'sec-') === true) {
                continue;
            }

            $normalized[$name] = $headerValue;
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{body: string, type: string}
     */
    private function getBinaryViaForwardProxy(string $url, array $options): array
    {
        $proxyUrl = 'http://' . $this->forwardProxyHost . ':' . $this->forwardProxyPort;
        $caFile = $this->resolveProxyCaFile();

        if ($this->insecureForwardProxy === true) {
            return $this->executeForwardProxyRequest($url, $options, $proxyUrl, null);
        }

        try {
            return $this->executeForwardProxyRequest($url, $options, $proxyUrl, $caFile);
        } catch (\ServerException $e) {
            $message = $e->getMessage();
            $isTlsError = stripos($message, 'certificate') !== false || stripos($message, 'ssl') !== false;

            if ($isTlsError === true && $caFile !== null && $this->configuredCaFile === null) {
                $this->log('warning', 'Trawl forward proxy TLS failure, refreshing CA and retrying: ' . $message);
                if (is_file($caFile) === true) {
                    @unlink($caFile);
                }
                $freshCa = $this->resolveProxyCaFile();
                if ($freshCa !== null) {
                    return $this->executeForwardProxyRequest($url, $options, $proxyUrl, $freshCa);
                }
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return array{body: string, type: string}
     */
    private function executeForwardProxyRequest(string $url, array $options, string $proxyUrl, ?string $caFile): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throwServerException('Failed to initialize cURL for forward proxy');
        }

        $curlHeaders = $this->buildCurlHeaders($options['headers'] ?? null);
        $currentHost = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $limit = $this->resolveBodyLimit(self::toInt($options['max_size'] ?? 0, 0));

        $curlOptions = [
            CURLOPT_PROXY => $proxyUrl,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_ENCODING => '',
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];

        if ($caFile !== null && $caFile !== '') {
            $curlOptions[CURLOPT_CAINFO] = $caFile;
            $curlOptions[CURLOPT_SSL_VERIFYPEER] = true;
            $curlOptions[CURLOPT_SSL_VERIFYHOST] = 2;
        } else {
            $curlOptions[CURLOPT_SSL_VERIFYPEER] = false;
            $curlOptions[CURLOPT_SSL_VERIFYHOST] = 0;
        }

        curl_setopt_array($ch, $curlOptions);

        $buffer = '';
        $tripped = false;
        $responseHeaders = '';
        $this->installBodyLimit($ch, $limit, $buffer, $tripped, $responseHeaders);

        $currentUrl = $url;
        $effectiveUrl = $url;
        $finalCode = 0;
        $finalBody = '';
        $finalContentType = '';

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if ($currentUrl === '') {
                throwServerException('Forward proxy: empty URL');
            }
            curl_setopt($ch, CURLOPT_URL, $currentUrl);

            $hopHeaders = $curlHeaders;
            $cookieHeader = $this->buildCookieHeader($options['cookies'] ?? null, $currentHost);
            if ($cookieHeader !== '') {
                $hopHeaders[] = 'Cookie: ' . $cookieHeader;
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $hopHeaders);

            $execResult = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            $curlErrno = curl_errno($ch);
            $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            $effectiveUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);

            if ($tripped === true || $curlErrno === \CURLE_ABORTED_BY_CALLBACK || $curlErrno === \CURLE_FILESIZE_EXCEEDED) {
                throwServerException(sprintf('Forward proxy size limit exceeded (%d bytes) for %s', $limit ?? 0, $url));
            }

            if ($execResult !== true || $curlErrno !== 0) {
                $hint = $httpCode === 0 ? ' (check MITM_ENABLED=true on the Trawl server and that port ' . $this->forwardProxyPort . ' is reachable)' : '';
                throwServerException(sprintf('Forward proxy failed for %s: %s%s', $currentUrl, $error, $hint));
            }

            if ($httpCode < 300 || $httpCode >= 400) {
                $finalCode = $httpCode;
                $finalBody = $buffer;
                $finalContentType = is_string($contentType) === true ? $contentType : '';
                break;
            }

            $location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            if (is_string($location) === false || $location === '') {
                $finalCode = $httpCode;
                $finalBody = $buffer;
                $finalContentType = is_string($contentType) === true ? $contentType : '';
                break;
            }

            $nextUrl = $this->resolveRedirectLocation($currentUrl, $location);
            if ($nextUrl === null || $nextUrl === '') {
                throwServerException(sprintf('Forward proxy: invalid redirect location %s', $location));
            }

            $currentHost = (string) (parse_url($nextUrl, PHP_URL_HOST) ?? '');
            $currentUrl = $nextUrl;
        }

        if ($finalCode === 0) {
            throwServerException(sprintf('Forward proxy exceeded %d redirects for %s', self::MAX_REDIRECTS, $url));
        }

        if ($finalCode < 200 || $finalCode >= 300) {
            $this->log('error', 'Forward proxy non-2xx', ['url' => $url, 'http_code' => $finalCode]);
            throwServerException(sprintf('Forward proxy failed for %s: HTTP %d', $url, $finalCode));
        }

        $type = trim($finalContentType) !== '' ? trim(explode(';', $finalContentType)[0]) : $this->mimeFromUrl($effectiveUrl !== '' ? $effectiveUrl : $url);

        $this->log('info', 'Binary fetched via forward proxy', [
            'url' => $url,
            'final_url' => $currentUrl,
            'http_code' => $finalCode,
            'content_type' => $type,
            'size' => strlen($finalBody),
        ]);

        return ['body' => $finalBody, 'type' => $type];
    }

    private function resolveRedirectLocation(string $baseUrl, string $location): ?string
    {
        if ($location === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $parsed = parse_url($baseUrl);
        if (is_array($parsed) === false || isset($parsed['scheme'], $parsed['host']) === false) {
            return null;
        }
        $scheme = $parsed['scheme'];
        $host = $parsed['host'];
        $port = isset($parsed['port']) === true ? ':' . $parsed['port'] : '';
        if (str_starts_with($location, '//') === true) {
            return $scheme . ':' . $location;
        }
        if (str_starts_with($location, '/') === true) {
            return $scheme . '://' . $host . $port . $location;
        }
        $path = $parsed['path'] ?? '/';
        $slash = strrpos($path, '/');
        $dir = $slash === false ? '/' : substr($path, 0, $slash + 1);
        return $scheme . '://' . $host . $port . $dir . $location;
    }

    private function resolveProxyCaFile(): ?string
    {
        if ($this->configuredCaFile !== null) {
            if (is_readable($this->configuredCaFile) === true) {
                return $this->configuredCaFile;
            }
            $this->log('warning', 'Configured Trawl CA file is not readable: ' . $this->configuredCaFile);
            return null;
        }

        $caFile = sys_get_temp_dir() . '/trawl_proxy_ca_' . md5($this->apiUrl) . '.crt';
        if (is_readable($caFile) === true) {
            $size = filesize($caFile);
            if ($size !== false && $size > 0) {
                return $caFile;
            }
        }

        return $this->downloadProxyCa($caFile);
    }

    private function downloadProxyCa(string $destination): ?string
    {
        $ch = curl_init($this->apiUrl . '/proxy-ca.crt');
        if ($ch === false) {
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false || $httpCode !== 200) {
            $this->log('warning', 'Failed to download Trawl proxy CA');
            return null;
        }

        $pem = (string) $response;
        if (str_contains($pem, 'BEGIN CERTIFICATE') === false) {
            $this->log('warning', 'Trawl proxy CA endpoint returned no certificate');
            return null;
        }

        $tmp = $destination . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $pem) === false) {
            $this->log('warning', 'Failed to write Trawl proxy CA to temp file');
            return null;
        }
        @chmod($tmp, 0600);
        if (@rename($tmp, $destination) === false) {
            @unlink($tmp);
            $this->log('warning', 'Failed to install Trawl proxy CA');
            return null;
        }

        $fingerprint = hash_file('sha256', $destination);
        $cacheKey = 'trawl_ca_fp_' . md5($this->apiUrl);
        $knownFp = $this->cache !== null ? $this->cache->get($cacheKey) : null;
        if ($knownFp !== null && $knownFp !== $fingerprint) {
            $this->log('warning', 'Trawl proxy CA fingerprint changed - clients must re-import the new CA', [
                'old' => (string) $knownFp,
                'new' => $fingerprint,
            ]);
        }
        if ($this->cache !== null) {
            $this->cache->set($cacheKey, $fingerprint, 86400 * 30);
        }

        return $destination;
    }

    /**
     * @return list<string>
     */
    private function buildCurlHeaders(mixed $headers): array
    {
        if (is_array($headers) === false) {
            return [];
        }

        $curlHeaders = [];
        foreach ($headers as $key => $value) {
            $valueStr = self::toString($value);
            if ($valueStr === '') {
                continue;
            }
            $valueStr = $this->sanitizeHeaderValue($valueStr);
            if (is_string($key) === true) {
                if ($key !== '' && $this->isValidHeaderName($key) === true) {
                    $curlHeaders[] = $key . ': ' . $valueStr;
                }
            } else {
                if (str_contains($valueStr, ':') === false) {
                    continue;
                }
                $parts = explode(':', $valueStr, 2);
                $name = trim($parts[0]);
                if ($this->isValidHeaderName($name) === true) {
                    $curlHeaders[] = $name . ': ' . trim($parts[1]);
                }
            }
        }

        return $curlHeaders;
    }

    private function buildCookieHeader(mixed $cookies, string $host): string
    {
        if (is_array($cookies) === false || $host === '') {
            return '';
        }

        $host = strtolower($host);
        $pairs = [];
        foreach ($cookies as $cookie) {
            if (is_array($cookie) === false) {
                continue;
            }
            $name = self::toString($cookie['name'] ?? '');
            $value = self::toString($cookie['value'] ?? '');
            if ($name === '') {
                continue;
            }
            $domain = strtolower(ltrim(self::toString($cookie['domain'] ?? ''), '.'));
            if ($domain !== '' && $host !== $domain && str_ends_with($host, '.' . $domain) === false) {
                continue;
            }
            $pairs[] = $name . '=' . $value;
        }

        return implode('; ', $pairs);
    }

    private function mimeFromUrl(string $url): string
    {
        $urlPath = parse_url($url, PHP_URL_PATH);
        $extension = strtolower(pathinfo(is_string($urlPath) === true ? $urlPath : '', PATHINFO_EXTENSION));

        $mimeMap = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'svg' => 'image/svg+xml',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'pdf' => 'application/pdf',
        ];

        return $mimeMap[$extension] ?? 'application/octet-stream';
    }

    private function assertPublicUrl(string $url): void
    {
        if ($this->allowPrivateTargets === true) {
            return;
        }
        if ($this->isPrivateUrl($url) === true) {
            throwClientException('Trawl proxy refuses private/loopback/link-local targets: ' . $url);
        }
    }

    private function isPrivateUrl(string $url): bool
    {
        $parsed = parse_url($url);
        if (is_array($parsed) === false || isset($parsed['host']) === false) {
            return true;
        }
        $host = $parsed['host'];
        if ($host === '') {
            return true;
        }

        $lower = strtolower($host);
        if ($lower === 'localhost' || str_ends_with($lower, '.localhost') === true || str_ends_with($lower, '.local') === true) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records) === false || $records === []) {
            return false;
        }

        foreach ($records as $record) {
            $ip = $record['ip'] ?? ($record['ipv6'] ?? null);
            if (is_string($ip) === false || $ip === '') {
                continue;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeCookies(mixed $cookies, string $url): array
    {
        if (is_array($cookies) === false || $cookies === []) {
            return [];
        }
        if (count($cookies) > 200) {
            throwClientException('Trawl accepts at most 200 cookies per request');
        }

        $defaultDomain = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $chars = 0;
        $normalized = [];

        foreach ($cookies as $cookie) {
            if (is_array($cookie) === false) {
                continue;
            }
            $name = self::toString($cookie['name'] ?? '');
            $value = self::toString($cookie['value'] ?? '');
            if ($name === '') {
                continue;
            }
            $chars += strlen($name) + strlen($value);
            if ($chars > 1_000_000) {
                throwClientException('Trawl cookie input exceeds the 1 MB size limit');
            }

            $domain = self::toString($cookie['domain'] ?? '');
            $path = self::toString($cookie['path'] ?? '');
            if ($path !== '' && str_starts_with($path, '/') === false) {
                throwClientException('Trawl cookie path must start with /');
            }

            $expires = null;
            if (isset($cookie['expires']) === true) {
                $expires = self::toInt($cookie['expires'], -1);
                if ($expires < 0 && $expires !== -1) {
                    throwClientException('Trawl cookie expires must be Unix seconds or -1');
                }
            } elseif (isset($cookie['expiry']) === true) {
                $expires = self::toInt($cookie['expiry'], -1);
                if ($expires < 0 && $expires !== -1) {
                    throwClientException('Trawl cookie expiry must be Unix seconds or -1');
                }
            }

            $sameSite = isset($cookie['sameSite']) === true ? self::toString($cookie['sameSite']) : null;
            if ($sameSite !== null && $sameSite !== '' && in_array($sameSite, ['Strict', 'Lax', 'None'], true) === false) {
                throwClientException('Trawl cookie sameSite must be Strict, Lax, or None');
            }

            $entry = [
                'name' => $name,
                'value' => $value,
                'domain' => $domain !== '' ? $domain : $defaultDomain,
                'path' => $path !== '' ? $path : '/',
            ];
            if ($expires !== null) {
                $entry['expires'] = $expires;
            }
            if (isset($cookie['httpOnly']) === true) {
                $entry['httpOnly'] = (bool) $cookie['httpOnly'];
            }
            if (isset($cookie['secure']) === true) {
                $entry['secure'] = (bool) $cookie['secure'];
            }
            if ($sameSite !== null && $sameSite !== '') {
                $entry['sameSite'] = $sameSite;
            }

            $normalized[] = $entry;
        }

        return $normalized;
    }

    private function validateSessionId(string $id): bool
    {
        return preg_match(self::SESSION_ID_PATTERN, $id) === 1;
    }

    private function isValidHeaderName(string $name): bool
    {
        return preg_match('/^[!#$%&\'*+.^_`|~0-9a-z-]+$/i', $name) === 1;
    }

    private function sanitizeHeaderValue(string $value): string
    {
        return preg_replace('/[\x00\r\n]/', '', $value) ?? '';
    }

    /**
     * Effective decoded-body limit in bytes. HTTP_MAX_FILESIZE is expressed in MiB,
     * the same convention getContents() uses ((int) $value * 2 ** 20). A per-request
     * max_size (bytes) only tightens it. Null when neither is set, matching getContents().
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
     * Decoded-body size guard mirroring CurlHttpClient: the write callback counts
     * DECODED bytes (CURLOPT_ENCODING='' decodes transparently) and aborts as soon
     * as the limit is crossed, so a decompression bomb cannot balloon in memory.
     * MAXFILESIZE_LARGE + XFERINFOFUNCTION add a cheap pre-decode exit. The header
     * callback resets the buffer on each HTTP status line so only the current
     * response body is kept across redirects.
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
     * @return array<string, mixed>
     */
    private function healthProbe(string $url): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throwServerException('Failed to initialize cURL for health probe');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::HEALTH_TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::HEALTH_TIMEOUT_SECONDS,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($response === false || $httpCode !== 200) {
            throwServerException('Trawl health probe failed (HTTP ' . $httpCode . ')');
        }

        $decoded = json_decode((string) $response, true, 512, JSON_THROW_ON_ERROR);
        if (is_array($decoded) === false) {
            throwServerException('Trawl health probe returned non-array JSON');
        }
        return $decoded;
    }
}
