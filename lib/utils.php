<?php

declare(strict_types=1);

namespace RSSBridge\Utils;

final class Url
{
    /** @var array<string, string>|null */
    private static ?array $mimeMap = null;

    private const MIME_TYPES = [
        'jpg'   => 'image/jpeg',
        'jpeg'  => 'image/jpeg',
        'gif'   => 'image/gif',
        'png'   => 'image/png',
        'webp'  => 'image/webp',
        'avif'  => 'image/avif',
        'svg'   => 'image/svg+xml',
        'image' => 'image/*',
        'mp3'   => 'audio/mpeg',
        'mp4'   => 'video/mp4',
        'webm'  => 'video/webm',
        'pdf'   => 'application/pdf',
        'json'  => 'application/json',
        'xml'   => 'application/xml',
        'rss'   => 'application/rss+xml',
        'atom'  => 'application/atom+xml',
        'html'  => 'text/html',
        'htm'   => 'text/html',
        'css'   => 'text/css',
        'js'    => 'application/javascript',
        'txt'   => 'text/plain',
    ];

    public static function getCurrentUrl(): string
    {
        return self::getBaseUrl() . self::serverValue('REQUEST_URI', '/');
    }

    public static function getCanonicalUrl(): string
    {
        $params = $_GET;
        unset($params['token'], $params['_'], $params['_error_time']);

        $customTimeoutEnabled = filter_var(getenv('CACHE_CUSTOM_TIMEOUT'), FILTER_VALIDATE_BOOLEAN);
        if ($customTimeoutEnabled === false) {
            unset($params['_cache_timeout']);
        }

        $clean = [];
        foreach ($params as $key => $value) {
            if (is_string($value) === true) {
                $clean[(string) $key] = $value;
            }
        }
        ksort($clean);

        $path = parse_url(self::serverValue('REQUEST_URI', '/'), PHP_URL_PATH);
        if (is_string($path) === false || $path === '') {
            $path = '/';
        }

        $query = http_build_query($clean);

        return self::getBaseUrl() . $path . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Base URL for self-referential links. Prefers the configured, validated
     * DOMAIN so canonical feed identifiers never depend on the client-supplied
     * Host header (cache-poisoning / feed-identity protection). Falls back to
     * the request host only when DOMAIN is unavailable.
     */
    private static function getBaseUrl(): string
    {
        $domain = getenv('DOMAIN');
        if (is_string($domain) === true && $domain !== '') {
            $parts = parse_url($domain);
            if (is_array($parts) === true && isset($parts['scheme'], $parts['host']) === true) {
                $base = $parts['scheme'] . '://' . $parts['host'];
                if (isset($parts['port']) === true) {
                    $base .= ':' . $parts['port'];
                }
                return $base;
            }
        }

        $https = self::serverValue('HTTPS', '');
        $proto = self::serverValue('HTTP_X_FORWARDED_PROTO', '');
        if ($proto !== '') {
            $https = ($proto === 'https') ? 'on' : '';
        }
        $host = self::serverValue('HTTP_HOST', self::serverValue('SERVER_NAME', 'localhost'));
        $scheme = ($https === 'on') ? 'https' : 'http';
        return sprintf('%s://%s', $scheme, $host);
    }

    /**
     * Reads a $_SERVER entry as string. Non-scalar values yield $default.
     */
    private static function serverValue(string $key, string $default): string
    {
        $value = $_SERVER[$key] ?? null;

        if (is_string($value) === true) {
            return $value;
        }
        if (is_int($value) === true || is_float($value) === true) {
            return (string) $value;
        }
        return $default;
    }

    public static function createSaneExceptionMessage(\Throwable $e): string
    {
        return sprintf(
            '%s: %s in %s line %s',
            get_class($e),
            self::sanitizeRoot($e->getMessage()),
            self::sanitizeRoot($e->getFile()),
            $e->getLine()
        );
    }

    /**
     * @return list<array{file: string, line: int|null, class: string|null, type: string|null, function: string|null}>
     */
    public static function traceFromException(\Throwable $e): array
    {
        $frames = array_reverse($e->getTrace());
        $frames[] = [
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ];
        $trace = [];
        foreach ($frames as $frame) {
            $trace[] = [
                'file'     => self::sanitizeRoot(($frame['file'] ?? '')),
                'line'     => isset($frame['line']) === true ? $frame['line'] : null,
                'class'    => isset($frame['class']) === true ? $frame['class'] : null,
                'type'     => isset($frame['type']) === true ? $frame['type'] : null,
                'function' => isset($frame['function']) === true ? $frame['function'] : null,
            ];
        }
        return $trace;
    }

    /**
     * @param list<array{file: string, line: int|null, class: string|null, type: string|null, function: string|null}> $trace
     * @return list<string>
     */
    public static function traceToCallPoints(array $trace): array
    {
        return array_map(fn(array $frame): string => self::frameToCallPoint($frame), $trace);
    }

    /**
     * @param array{file: string, line: int|null, class: string|null, type: string|null, function: string|null} $frame
     */
    public static function frameToCallPoint(array $frame): string
    {
        if (($frame['class'] ?? '') !== '') {
            return sprintf(
                '%s(%s): %s%s%s()',
                $frame['file'],
                (string)$frame['line'],
                $frame['class'],
                (string)$frame['type'],
                (string)$frame['function'],
            );
        }
        if (($frame['function'] ?? '') !== '') {
            return sprintf(
                '%s(%s): %s()',
                $frame['file'],
                (string)$frame['line'],
                $frame['function'],
            );
        }
        return sprintf('%s(%s)', $frame['file'], (string)$frame['line']);
    }

    public static function sanitizeRoot(string $filePath): string
    {
        $root = dirname(__DIR__);
        return self::sanitizePathName($filePath, $root);
    }

    public static function sanitizePathName(string $s, string $pathName): string
    {
        return str_replace([$pathName . '/', $pathName], '', $s);
    }

    public static function isHtml(string $text): bool
    {
        return strlen(strip_tags($text)) !== strlen($text);
    }

    public static function parseMimeType(string $url): string
    {
        if (str_starts_with($url, 'data:') === true) {
            if (preg_match('~^data:([a-z0-9!#$&^_.+-]+/[a-z0-9!#$&^_.+-]+)~i', $url, $m) === 1) {
                return strtolower($m[1]);
            }
            return 'text/plain';
        }

        $mime = self::mimeMap();

        $cleanUrl = $url;
        if (($qpos = strpos($cleanUrl, '?')) !== false) {
            $cleanUrl = substr($cleanUrl, 0, $qpos);
        }
        if (($hpos = strpos($cleanUrl, '#')) !== false) {
            $cleanUrl = substr($cleanUrl, 0, $hpos);
        }

        $ext = strtolower(pathinfo($cleanUrl, PATHINFO_EXTENSION));
        if ($ext !== '' && isset($mime[$ext]) === true) {
            return $mime[$ext];
        }

        return 'application/octet-stream';
    }

    /**
     * @return array<string, string>
     */
    private static function mimeMap(): array
    {
        if (self::$mimeMap !== null) {
            return self::$mimeMap;
        }

        $mime = self::MIME_TYPES;
        $openBasedir = ini_get('open_basedir');

        if (($openBasedir === '' || $openBasedir === false) && is_readable('/etc/mime.types') === true) {
            $file = fopen('/etc/mime.types', 'r');
            if ($file !== false) {
                while (($line = fgets($file)) !== false) {
                    $line = trim((string) preg_replace('/#.*/', '', $line));
                    if ($line === '') {
                        continue;
                    }
                    $parts = preg_split('/\s+/', $line);
                    if ($parts === false || count($parts) < 2) {
                        continue;
                    }
                    $type = array_shift($parts);
                    foreach ($parts as $part) {
                        $mime[$part] = $type;
                    }
                }
                fclose($file);
            }
        }

        self::$mimeMap = $mime;
        return self::$mimeMap;
    }

    public static function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = $bytes > 0 ? (int)floor(log($bytes, 1024)) : 0;
        $pow = min($pow, count($units) - 1);
        $bytes /= 1024 ** $pow;
        return round($bytes, $precision) . ' ' . $units[$pow];
    }

    public static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable();
    }

    /**
     * Sanitizes a query string by redacting sensitive parameter values.
     *
     * Parameters whose names contain known sensitive keywords (token, api_key,
     * secret, password, auth, credentials) are replaced with [REDACTED] to
     * prevent secrets from leaking into logs, error pages, or issue reports.
     *
     * @param string $queryString Raw query string (without leading '?').
     * @return string Sanitized query string safe for display.
     */
    public static function sanitizeQueryString(string $queryString): string
    {
        if ($queryString === '') {
            return '';
        }

        parse_str($queryString, $params);

        if ($params === []) {
            return '';
        }

        $sensitiveKeywords = [
            'token',
            'api_key',
            'apikey',
            'api-key',
            'secret',
            'password',
            'passwd',
            'auth',
            'credential',
            'session',
        ];

        foreach ($params as $key => $value) {
            $lowerKey = strtolower((string) $key);
            foreach ($sensitiveKeywords as $keyword) {
                if (str_contains($lowerKey, $keyword) === true) {
                    $params[$key] = '[REDACTED]';
                    break;
                }
            }
        }

        return http_build_query($params);
    }
}
