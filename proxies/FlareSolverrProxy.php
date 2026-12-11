<?php

declare(strict_types=1);

namespace RSSBridge\Proxies;

use RSSBridge\Http\FeedDeadline;

final class FlareSolverrProxy extends ProxyAbstract
{
    private const string SESSION_FLAG_PREFIX = 'flaresolverr_session_created_';
    private const int SESSION_FLAG_TTL = 86400;
    private const string SESSION_LOCK_PREFIX = 'flaresolverr_session_lock_';
    private const int CURL_TIMEOUT_HEADROOM = 30;
    private const int DEADLINE_RESERVE_SECONDS = 3;

    private const int MIN_TIMEOUT_MS = 1000;
    private const int MAX_TIMEOUT_MS = 600000;

    private const int MAX_REDIRECTS = 5;
    private const int HEALTH_TIMEOUT_SECONDS = 5;

    private string $baseUrl = '';
    private string $apiUrl = '';
    private string $sessionName = '';
    private int $maxTimeoutMs = 180000;
    private ?int $sessionTtlMinutes = null;
    private bool $allowPrivateTargets = false;

    protected function initialize(): void
    {
        $this->baseUrl = rtrim(self::toString($this->config['url'] ?? ''), '/');
        $this->apiUrl = $this->baseUrl . '/v1';
        $this->sessionName = self::toString($this->config['session_name'] ?? 'rss_bridge_session', 'rss_bridge_session');
        $this->maxTimeoutMs = max(
            self::MIN_TIMEOUT_MS,
            min(
                self::MAX_TIMEOUT_MS,
                self::toInt($this->config['timeout'] ?? 180000, 180000)
            )
        );
        $this->timeout = intdiv($this->maxTimeoutMs, 1000) + self::CURL_TIMEOUT_HEADROOM;
        $ttlMinutes = self::toInt($this->config['session_ttl_minutes'] ?? 0, 0);
        $this->sessionTtlMinutes = $ttlMinutes > 0 ? $ttlMinutes : null;
        $this->allowPrivateTargets = self::toBool($this->config['allow_private_targets'] ?? false, false);
    }

    public function getName(): string
    {
        return 'FlareSolverr';
    }

    public function isAvailable(): bool
    {
        if ($this->baseUrl === '') {
            return false;
        }

        try {
            $response = $this->healthProbe($this->baseUrl . '/health');
            return ($response['status'] ?? '') === 'ok';
        } catch (\Exception $e) {
            $this->log('warning', 'FlareSolverr unavailable: ' . $e->getMessage());
            return false;
        }
    }

    protected function validateResponse(string $response): bool
    {
        if ($response === '') {
            return false;
        }

        $markers = [
            '<title>just a moment',
            '<title>checking your browser',
            '<title>attention required! | cloudflare',
            '<title>ddos-guard',
            'cf-browser-verification',
            'window._cf_chl_opt',
            'id="challenge-form"',
            'id="cf-challenge-running"',
        ];

        foreach ($markers as $marker) {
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
        $this->assertPublicUrl($url);

        $payload = $this->buildRequestPayload($url, $options, false);
        $response = $this->executeWithSessionRecovery($payload);

        $html = $this->extractSolutionHtml($response);
        if ($html === null) {
            throwServerException('FlareSolverr did not return HTML content');
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{body: string, type: string}
     */
    public function getBinary(string $url, array $options = []): array
    {
        $this->log('info', 'Fetching binary %s via FlareSolverr');
        $this->assertPublicUrl($url);

        $payload = $this->buildRequestPayload($url, $options, true);
        $response = $this->executeWithSessionRecovery($payload);

        $solution = $response['solution'] ?? null;
        if (is_array($solution) === false) {
            throwServerException('FlareSolverr did not return a solution');
        }

        $userAgent = self::toString($solution['userAgent'] ?? '');

        $rawCookies = $solution['cookies'] ?? [];
        $cookieList = [];
        if (is_array($rawCookies) === true) {
            foreach ($rawCookies as $c) {
                if (is_array($c) === true) {
                    $cookieList[] = $c;
                }
            }
        }

        // NOTE: cf_clearance is bound to FlareSolverr's IP + UA + TLS fingerprint.
        // A direct curl fetch from RSS-Bridge differs in IP and TLS, so Cloudflare
        // may re-challenge. For reliable CF-protected binaries prefer the Trawl MITM path.
        return $this->fetchBinaryDirect($url, $userAgent, $cookieList, $options);
    }

    private function feedHardDeadline(): ?float
    {
        if (FeedDeadline::started() === false) {
            return null;
        }
        $requestStart = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $anchor = (is_float($requestStart) === true || is_int($requestStart) === true) ? (float) $requestStart : microtime(true);
        return $anchor + FeedDeadline::hardBudgetSeconds();
    }

    private function clampSecondsToDeadline(int $seconds): int
    {
        $deadline = $this->feedHardDeadline();
        if ($deadline === null) {
            return $seconds;
        }
        $remaining = (int) floor($deadline - microtime(true)) - self::DEADLINE_RESERVE_SECONDS;
        return max(1, min($seconds, $remaining));
    }

    private function clampTimeoutMs(int $timeoutMs): int
    {
        $deadline = $this->feedHardDeadline();
        if ($deadline === null) {
            return $timeoutMs;
        }
        $budgetMs = (int) floor(($deadline - microtime(true) - self::CURL_TIMEOUT_HEADROOM - self::DEADLINE_RESERVE_SECONDS) * 1000);
        return max(self::MIN_TIMEOUT_MS, min($timeoutMs, $budgetMs));
    }

    private function hasTimeForRetry(int $delaySeconds): bool
    {
        $deadline = $this->feedHardDeadline();
        if ($deadline === null) {
            return true;
        }
        $needed = $delaySeconds + self::CURL_TIMEOUT_HEADROOM + self::DEADLINE_RESERVE_SECONDS + 1;
        return $deadline - microtime(true) > $needed;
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
                    $delay = 2 ** ($attempt - 1);
                    if ($this->hasTimeForRetry($delay) === false) {
                        break;
                    }
                    sleep($delay);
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

        if (isset($payload['maxTimeout']) === true) {
            $payload['maxTimeout'] = $this->clampTimeoutMs(self::toInt($payload['maxTimeout'], $this->maxTimeoutMs));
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

        // solution.response carries the whole page HTML inside the JSON envelope.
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
            throwServerException(sprintf('FlareSolverr response size limit exceeded (%d bytes) for %s', $limit ?? 0, $url));
        }

        if ($execResult !== true || $curlErrno !== 0) {
            $this->log('error', 'FlareSolverr request failed', ['url' => $url, 'error' => $error]);
            throwServerException('FlareSolverr request failed: ' . ($error !== '' ? $error : 'no response'));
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
            $this->log('error', 'Invalid JSON response from FlareSolverr', ['http_code' => $httpCode, 'response' => substr($body, 0, 500)]);
            throwServerException(sprintf('FlareSolverr returned invalid JSON (HTTP %d): %s', $httpCode, substr($body, 0, 200)));
        }

        /** @var array<string, mixed> $result */

        if (($result['status'] ?? '') !== 'ok') {
            $apiMessage = self::toString($result['message'] ?? $result['error'] ?? 'Unknown error', 'Unknown error');
            $this->log('error', 'FlareSolverr API error', ['http_code' => $httpCode, 'message' => $apiMessage]);
            throwServerException('FlareSolverr API error: ' . $apiMessage);
        }

        if ($httpCode !== 200) {
            throwServerException(sprintf('FlareSolverr returned HTTP %d with a successful status', $httpCode));
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function buildRequestPayload(string $url, array $options, bool $returnOnlyCookies): array
    {
        $waitMs = $returnOnlyCookies === true ? 0 : $this->calculateWaitTime($url, $options);
        $requestedTimeout = self::toInt($options['timeout'] ?? $this->maxTimeoutMs, $this->maxTimeoutMs);
        $clampedTimeout = max(self::MIN_TIMEOUT_MS, min(self::MAX_TIMEOUT_MS, $requestedTimeout));

        $payload = [
            'cmd' => 'request.get',
            'url' => $url,
            'maxTimeout' => $clampedTimeout,
            'waitInSeconds' => max(0, intdiv($waitMs, 1000)),
        ];

        if ($returnOnlyCookies === true) {
            $payload['returnOnlyCookies'] = true;
        }

        $cookies = $this->normalizeCookies(self::mergedCookies($options['cookies'] ?? null, $options['headers'] ?? null, $url));
        if ($cookies !== []) {
            $payload['cookies'] = $cookies;
        }

        if ($this->sessionName !== '') {
            $payload['session'] = $this->sessionName;
            if ($this->sessionTtlMinutes !== null) {
                $payload['session_ttl_minutes'] = $this->sessionTtlMinutes;
            }
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function executeWithSessionRecovery(array $payload): array
    {
        if ($this->sessionName === '') {
            return $this->request('POST', $this->apiUrl, $payload);
        }

        $this->ensureSession();

        // FlareSolverr's shared WebDriver is not concurrency-safe (issue #1685).
        // Serialize access with a cross-process lease; when another worker holds it,
        // fall back to a temporary session-less instance instead of blocking.
        if ($this->cache !== null) {
            $lockKey = self::SESSION_LOCK_PREFIX . md5($this->sessionName);
            $lockTtl = $this->curlTimeoutSeconds($payload) * 2 + 60;
            if ($this->cache->acquireLock($lockKey, $lockTtl) === false) {
                $this->log('info', 'FlareSolverr session busy, using a temporary instance');
                return $this->request('POST', $this->apiUrl, $this->withoutSession($payload));
            }
            try {
                return $this->scrapeWithSession($payload);
            } finally {
                $this->cache->releaseLock($lockKey);
            }
        }

        return $this->request('POST', $this->apiUrl, $this->withoutSession($payload));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withoutSession(array $payload): array
    {
        unset($payload['session'], $payload['session_ttl_minutes']);
        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function scrapeWithSession(array $payload): array
    {
        try {
            return $this->request('POST', $this->apiUrl, $payload);
        } catch (\Exception $e) {
            if (stripos($e->getMessage(), 'session') === false) {
                throw $e;
            }

            $this->log('warning', 'FlareSolverr session error, recreating session and retrying: ' . $e->getMessage());
            $this->invalidateSessionFlag();
            $this->ensureSession();

            return $this->request('POST', $this->apiUrl, $payload);
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function calculateWaitTime(string $url, array $options): int
    {
        if (isset($options['wait']) === true) {
            return self::toInt($options['wait'], 5000);
        }

        $parsedHost = parse_url($url, PHP_URL_HOST);
        $domain = is_string($parsedHost) === true ? $parsedHost : 'unknown';

        if ($this->cache !== null) {
            $cacheKey = 'flaresolverr_domain_visited_' . md5($domain);
            if ($this->cache->get($cacheKey) !== null) {
                return 2000;
            }
            $this->cache->set($cacheKey, time(), 3600);
        }

        return 5000;
    }

    private function ensureSession(): void
    {
        if ($this->sessionName === '') {
            return;
        }

        $cacheKey = self::SESSION_FLAG_PREFIX . md5($this->sessionName);
        if ($this->cache !== null && $this->cache->get($cacheKey) !== null) {
            return;
        }

        $response = $this->request('POST', $this->apiUrl, ['cmd' => 'sessions.list']);
        $sessions = $response['sessions'] ?? [];
        $sessionExists = is_array($sessions) === true && in_array($this->sessionName, $sessions, true) === true;

        if ($sessionExists === false) {
            $this->log('info', 'Creating session: ' . $this->sessionName);
            $this->request('POST', $this->apiUrl, ['cmd' => 'sessions.create', 'session' => $this->sessionName]);
        }

        if ($this->cache !== null) {
            $this->cache->set($cacheKey, time(), self::SESSION_FLAG_TTL);
        }
    }

    private function invalidateSessionFlag(): void
    {
        if ($this->cache !== null && $this->sessionName !== '') {
            $this->cache->delete(self::SESSION_FLAG_PREFIX . md5($this->sessionName));
        }
    }

    private function isRetryableError(\Exception $e): bool
    {
        if ($e instanceof \JsonException) {
            return false;
        }

        $message = $e->getMessage();

        if (stripos($message, 'session') !== false) {
            return false;
        }

        $markers = [
            'Cloudflare has blocked this request',
            'Captcha detected',
            "Request parameter 'cmd'",
            "Request parameter 'url'",
            'Timeout after',
            'size limit exceeded',
        ];

        foreach ($markers as $marker) {
            if (stripos($message, $marker) !== false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function curlTimeoutSeconds(array $payload): int
    {
        if (isset($payload['maxTimeout']) === true) {
            $ms = max(self::MIN_TIMEOUT_MS, min(self::MAX_TIMEOUT_MS, self::toInt($payload['maxTimeout'], $this->maxTimeoutMs)));
            return $this->clampSecondsToDeadline(intdiv($ms, 1000) + self::CURL_TIMEOUT_HEADROOM);
        }

        return $this->clampSecondsToDeadline($this->timeout);
    }

    /**
     * @param array<string, mixed> $response
     */
    private function extractSolutionHtml(array $response): ?string
    {
        $solution = $response['solution'] ?? null;
        if (is_array($solution) === false) {
            return null;
        }

        $html = $solution['response'] ?? null;
        if (is_string($html) === false || $html === '') {
            return null;
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<array<string, mixed>> $cookies
     * @return array{body: string, type: string}
     */
    private function fetchBinaryDirect(string $url, string $userAgent, array $cookies, array $options): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throwServerException('Failed to initialize cURL');
        }

        $callerCookies = self::mergedCookies($options['cookies'] ?? null, $options['headers'] ?? null, $url);
        $allCookies = array_merge($cookies, $callerCookies);
        $limit = $this->resolveBodyLimit(self::toInt($options['max_size'] ?? 0, 0));
        $deadline = $this->feedHardDeadline();

        $curlOptions = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_ENCODING => '',
            CURLOPT_TIMEOUT => $this->clampSecondsToDeadline($this->timeout),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];

        if ($userAgent !== '') {
            $curlOptions[CURLOPT_USERAGENT] = $userAgent;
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
            if ($deadline !== null && microtime(true) >= $deadline - self::DEADLINE_RESERVE_SECONDS) {
                throwServerException(sprintf('Binary fetch exceeded the feed time budget for %s', $url));
            }
            if ($currentUrl === '') {
                throwServerException('Binary fetch: empty URL');
            }
            curl_setopt($ch, CURLOPT_URL, $currentUrl);
            curl_setopt($ch, CURLOPT_TIMEOUT, $this->clampSecondsToDeadline($this->timeout));

            $hopHeaders = self::mergedCookieHeaders($options['headers'] ?? [], $allCookies, $currentUrl);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $hopHeaders);

            $execResult = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            $curlErrno = curl_errno($ch);
            $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            $effectiveUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);

            if ($tripped === true || $curlErrno === \CURLE_ABORTED_BY_CALLBACK || $curlErrno === \CURLE_FILESIZE_EXCEEDED) {
                throwServerException(sprintf('Binary size limit exceeded (%d bytes) for %s', $limit ?? 0, $url));
            }

            if ($execResult !== true || $curlErrno !== 0) {
                $this->log('error', 'Binary fetch failed', ['url' => $currentUrl, 'http_code' => $httpCode, 'error' => $error]);
                throwServerException(sprintf('Binary fetch failed for %s: HTTP %d %s', $currentUrl, $httpCode, $error));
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
                throwServerException(sprintf('Binary fetch: invalid redirect location %s', $location));
            }

            $currentUrl = $nextUrl;
        }

        if ($finalCode === 0) {
            throwServerException(sprintf('Binary fetch exceeded %d redirects for %s', self::MAX_REDIRECTS, $url));
        }

        if ($finalCode < 200 || $finalCode >= 300) {
            $this->log('error', 'Binary fetch non-2xx', ['url' => $url, 'http_code' => $finalCode]);
            throwServerException(sprintf('Binary fetch failed for %s: HTTP %d', $url, $finalCode));
        }

        $type = trim($finalContentType) !== '' ? trim(explode(';', $finalContentType)[0]) : $this->mimeFromUrl($effectiveUrl !== '' ? $effectiveUrl : $url);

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
            throwClientException('FlareSolverr proxy refuses private/loopback/link-local targets: ' . $url);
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
    private function normalizeCookies(mixed $cookies): array
    {
        if (is_array($cookies) === false || $cookies === []) {
            return [];
        }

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

            $entry = ['name' => $name, 'value' => $value];
            $domain = self::toString($cookie['domain'] ?? '');
            if ($domain !== '') {
                $entry['domain'] = $domain;
            }
            $path = self::toString($cookie['path'] ?? '');
            $entry['path'] = $path !== '' ? $path : '/';

            $expiry = $cookie['expiry'] ?? $cookie['expires'] ?? null;
            if ($expiry !== null && is_numeric($expiry) === true) {
                $entry['expiry'] = (int) $expiry;
            }
            if (isset($cookie['secure']) === true) {
                $entry['secure'] = (bool) $cookie['secure'];
            }
            if (isset($cookie['httpOnly']) === true) {
                $entry['httpOnly'] = (bool) $cookie['httpOnly'];
            }
            $sameSite = self::toString($cookie['sameSite'] ?? '');
            if (in_array($sameSite, ['Strict', 'Lax', 'None'], true) === true) {
                $entry['sameSite'] = $sameSite;
            }

            $normalized[] = $entry;
        }

        return $normalized;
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
     * callback resets the buffer on each HTTP status line so only the final response
     * body is kept across redirects.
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
            throwServerException('FlareSolverr health probe failed (HTTP ' . $httpCode . ')');
        }

        $decoded = json_decode((string) $response, true, 512, JSON_THROW_ON_ERROR);
        if (is_array($decoded) === false) {
            throwServerException('FlareSolverr health probe returned non-array JSON');
        }
        return $decoded;
    }
}
