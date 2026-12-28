<?php

/**
 * HTTP client module containing request/response handling.
 *
 * @phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses
 * @phpcs:disable Generic.Files.OneClassPerFile.MultipleFound
 * @phpcs:disable Generic.Files.OneInterfacePerFile.MultipleFound
 * @phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols
 */

declare(strict_types=1);

namespace RSSBridge\Http;

use HttpException;

interface HttpClient
{
    /**
     * Performs an HTTP request and returns a Response.
     *
     * @param string $url The URL to request
     * @param array<string, mixed> $config Optional configuration
     * @throws \HttpException
     */
    public function request(string $url, array $config = []): Response;
}

final class IpResolver
{
    public const array DEFAULT_BLOCKED_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '192.88.99.0/24',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '2001::/32',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '64:ff9b:1::/48',
        '::/128',
        '::1/128',
        'fc00::/7',
        'fe80::/10',
        'ff00::/8',
    ];

    /** @var list<string> */
    private array $blockedCidrs;

    /** @var list<string> */
    private array $allowedCidrs;

    /** @var array<string, array{time: int, good: int, ttl: int, ips: list<string>}> */
    private static array $cache = [];

    /** @var array{bin: string, len: int}|null */
    private static ?array $nat64Prefix = null;
    private static bool $nat64PrefixLoaded = false;

    private const int CACHE_TTL = 60;
    private const int NEGATIVE_CACHE_TTL = 30;
    private const int STALE_GRACE = 120;
    private const int MAX_CACHE_ENTRIES = 512;

    /**
     * @param list<string>|string|null $blockedCidrs
     * @param list<string>|string|null $allowedCidrs
     */
    public function __construct(array|string|null $blockedCidrs = null, array|string|null $allowedCidrs = null)
    {
        $mergedBlocked = self::DEFAULT_BLOCKED_CIDRS;

        if ($blockedCidrs !== null) {
            if (is_string($blockedCidrs) === true) {
                $blockedCidrs = explode(',', $blockedCidrs);
            }
            foreach ($blockedCidrs as $cidr) {
                $cidr = trim($cidr);
                $normalizedCidr = self::normalizeToCidr($cidr);
                if ($normalizedCidr !== '' && self::isValidCidr($normalizedCidr) === true) {
                    $mergedBlocked[] = $normalizedCidr;
                }
            }
        }

        $this->blockedCidrs = array_values(array_unique($mergedBlocked));

        $mergedAllowed = [];
        if ($allowedCidrs !== null) {
            if (is_string($allowedCidrs) === true) {
                $allowedCidrs = explode(',', $allowedCidrs);
            }
            foreach ($allowedCidrs as $cidr) {
                $cidr = trim($cidr);
                $normalizedCidr = self::normalizeToCidr($cidr);
                if ($normalizedCidr !== '' && self::isValidCidr($normalizedCidr) === true) {
                    $mergedAllowed[] = $normalizedCidr;
                }
            }
        }

        $this->allowedCidrs = array_values(array_unique($mergedAllowed));
    }

    private static ?IpResolver $environmentResolver = null;

    public static function fromEnvironment(): IpResolver
    {
        if (self::$environmentResolver instanceof IpResolver === false) {
            $blocked = getenv('HTTP_BLOCKED_IP_RANGES');
            $blocked = $blocked !== false && $blocked !== '' ? $blocked : null;
            $allowed = getenv('HTTP_ALLOWED_IP_RANGES');
            $allowed = $allowed !== false && $allowed !== '' ? $allowed : null;
            self::$environmentResolver = new IpResolver($blocked, $allowed);
        }
        return self::$environmentResolver;
    }

    private static function normalizeToCidr(string $input): string
    {
        if ($input === '') {
            return '';
        }
        if (str_contains($input, '/') === true) {
            return $input;
        }
        if (filter_var($input, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $input . '/128';
        }
        if (filter_var($input, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $input . '/32';
        }
        return '';
    }

    /**
     * Resolves a hostname to its IP addresses through the process-wide DNS cache.
     *
     * Freshness honours the smallest DNS record TTL, capped at CACHE_TTL so the
     * rebinding window never grows. On a transient resolver failure the
     * last-known-good answers are served for up to STALE_GRACE seconds after
     * the last successful lookup (still SSRF-vetted by the caller at use time);
     * beyond that the resolver fails closed as before.
     *
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        $host = strtolower(rtrim($host, '.'));
        if ($host === '') {
            return [];
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $now = time();
        $cached = self::$cache[$host] ?? null;
        if ($cached !== null && ($now - $cached['time']) < $cached['ttl']) {
            return $cached['ips'];
        }

        $ips = [];
        $minTtl = self::CACHE_TTL;
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records) === true) {
            foreach ($records as $record) {
                $ip = $record['ip'] ?? ($record['ipv6'] ?? null);
                if (is_string($ip) === true && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $ips[] = $ip;
                    $recordTtl = $record['ttl'] ?? null;
                    if (is_int($recordTtl) === true && $recordTtl > 0) {
                        $minTtl = min($minTtl, $recordTtl);
                    }
                }
            }
        }

        $hasV4 = array_any($ips, static fn(string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false);
        if ($hasV4 === false) {
            $legacy = gethostbynamel($host);
            if (is_array($legacy) === true) {
                foreach ($legacy as $ip) {
                    $ips[] = $ip;
                }
            }
        }

        $ips = array_values(array_unique($ips));

        if ($ips === [] && $cached !== null && $cached['ips'] !== [] && ($now - $cached['good']) < self::STALE_GRACE) {
            // Transient failure: keep serving the vetted last-known-good IPs,
            // but re-arm a short window so DNS is retried soon. NXDOMAIN is
            // indistinguishable from a transient failure here, so a name that
            // truly disappeared also falls back until the grace expires.
            $entry = ['time' => $now, 'good' => $cached['good'], 'ttl' => self::NEGATIVE_CACHE_TTL, 'ips' => $cached['ips']];
            $result = $cached['ips'];
        } elseif ($ips === []) {
            $entry = ['time' => $now, 'good' => $cached['good'] ?? 0, 'ttl' => self::NEGATIVE_CACHE_TTL, 'ips' => []];
            $result = [];
        } else {
            $entry = ['time' => $now, 'good' => $now, 'ttl' => max(1, min(self::CACHE_TTL, $minTtl)), 'ips' => $ips];
            $result = $ips;
        }

        self::$cache[$host] = $entry;

        if (count(self::$cache) > self::MAX_CACHE_ENTRIES) {
            foreach (self::$cache as $name => $e) {
                if (($now - $e['time']) >= $e['ttl']) {
                    unset(self::$cache[$name]);
                }
            }
            uasort(self::$cache, static fn (array $a, array $b): int => $a['time'] <=> $b['time']);
            self::$cache = array_slice(self::$cache, -self::MAX_CACHE_ENTRIES, null, true);
        }

        return $result;
    }

    /**
     * Checks if an IP is allowed (not blocked).
     */
    public function isAllowed(string $ip): bool
    {
        return $this->isBlocked($ip) === false;
    }

    /**
     * Checks if an IP is blocked.
     */
    public function isBlocked(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }

        if ($this->isWhitelisted($ip) === true) {
            return false;
        }
        return array_any($this->blockedCidrs, fn(string $cidr): bool => self::matches($ip, $cidr) === true);
    }

    /**
     * Checks if an IP is whitelisted.
     */
    public function isWhitelisted(string $ip): bool
    {
        return array_any($this->allowedCidrs, fn(string $cidr): bool => self::matches($ip, $cidr) === true);
    }

    /**
     * Checks if an IP matches a CIDR range.
     *
     * The address is compared in its native family first, so IPv6 CIDRs
     * (::1/128, fc00::/7, user allowlists) keep matching IPv4-embedded forms
     * like ::1 or ::ffff:1.2.3.4. Only then is an embedded IPv4 extracted
     * (mapped / compatible / NAT64 / 6to4) and checked against IPv4 CIDRs,
     * so v4 rules still catch ::ffff:127.0.0.1 and 64:ff9b::7f00:1.
     */
    public static function matches(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        $ipBin = inet_pton($ip);
        $blockBin = inet_pton($parts[0]);
        if ($ipBin === false || $blockBin === false) {
            return false;
        }
        $bits = isset($parts[1]) === true ? (int) $parts[1] : strlen($blockBin) * 8;

        if (self::matchesBinary($ipBin, $blockBin, $bits) === true) {
            return true;
        }

        $embedded = self::unwrapEmbeddedV4($ipBin);
        if ($embedded !== $ipBin && strlen($blockBin) === 4) {
            return self::matchesBinary($embedded, $blockBin, $bits);
        }

        return false;
    }

    /**
     * Prefix comparison of two same-family binary addresses.
     */
    private static function matchesBinary(string $ipBin, string $blockBin, int $bits): bool
    {
        if (strlen($ipBin) !== strlen($blockBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $fullBytes = intdiv($bits, 8);
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($blockBin, 0, $fullBytes)) {
            return false;
        }
        $rem = $bits % 8;
        if ($rem === 0) {
            return true;
        }
        $mask = (0xff << (8 - $rem)) & 0xff;
        return (ord($ipBin[$fullBytes]) & $mask) === (ord($blockBin[$fullBytes]) & $mask);
    }

    /**
     * Unwraps IPv4-embedded IPv6 (mapped, compatible, NAT64, 6to4) to IPv4.
     */
    private static function unwrapEmbeddedV4(string $bin): string
    {
        if (strlen($bin) !== 16) {
            return $bin;
        }
        // 6to4 (2002::/16): the embedded IPv4 sits in bytes 2..5. Native IPv6
        // rules are checked first in matches(), so only embedded-private
        // forms get blocked here.
        if (str_starts_with($bin, "\x20\x02") === true) {
            return substr($bin, 2, 4);
        }
        $prefix = substr($bin, 0, 12);
        if (
            $prefix === str_repeat("\x00", 10) . "\xff\xff"
            || $prefix === str_repeat("\x00", 12)
            || $prefix === "\x00\x64\xff\x9b" . str_repeat("\x00", 8)
        ) {
            return substr($bin, 12);
        }
        // Optional Network-Specific NAT64 prefix (RFC 6052), e.g. when the
        // container's NAT64 does not use the well-known 64:ff9b::/96.
        $nsp = self::nat64Prefix();
        if ($nsp !== null && substr($bin, 0, intdiv($nsp['len'], 8)) === $nsp['bin']) {
            return self::extractNat64V4($bin, $nsp['len']);
        }
        return $bin;
    }

    /**
     * Loads HTTP_NAT64_PREFIX once per process. Accepts an IPv6 CIDR whose
     * length is one of 32/40/48/56/64/96 (RFC 6052). A bare IP, IPv4, or any
     * other length is ignored, leaving only the well-known prefix active.
     *
     * @return array{bin: string, len: int}|null
     */
    private static function nat64Prefix(): ?array
    {
        if (self::$nat64PrefixLoaded === true) {
            return self::$nat64Prefix;
        }
        self::$nat64PrefixLoaded = true;
        self::$nat64Prefix = null;

        $value = getenv('HTTP_NAT64_PREFIX');
        if ($value === false || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (str_contains($value, '/') === false) {
            return null;
        }
        [$base, $bitsStr] = explode('/', $value, 2);
        if (ctype_digit($bitsStr) === false) {
            return null;
        }
        $bits = (int) $bitsStr;
        if (in_array($bits, [32, 40, 48, 56, 64, 96], true) === false) {
            return null;
        }
        $bin = inet_pton($base);
        if ($bin === false || strlen($bin) !== 16) {
            return null;
        }
        self::$nat64Prefix = ['bin' => substr($bin, 0, intdiv($bits, 8)), 'len' => $bits];
        return self::$nat64Prefix;
    }

    /**
     * Extracts the embedded IPv4 from a NAT64 address per RFC 6052 section 2.2.
     * For prefixes other than /96 the 32 IPv4 bits are split around the
     * reserved "u" octet (byte 8).
     */
    private static function extractNat64V4(string $bin, int $prefixLen): string
    {
        $offsets = match ($prefixLen) {
            32 => [4, 5, 6, 7],
            40 => [5, 6, 7, 9],
            48 => [6, 7, 9, 10],
            56 => [7, 9, 10, 11],
            64 => [9, 10, 11, 12],
            default => [12, 13, 14, 15], // 96
        };
        return $bin[$offsets[0]] . $bin[$offsets[1]] . $bin[$offsets[2]] . $bin[$offsets[3]];
    }

    /**
     * Validates a CIDR notation string.
     */
    public static function isValidCidr(string $cidr): bool
    {
        [$ip, $bits] = str_contains($cidr, '/') === true ? explode('/', $cidr, 2) : [$cidr, null];
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($bits === null) {
            return true;
        }
        if (ctype_digit($bits) === false) {
            return false;
        }
        $max = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? 128 : 32;
        return (int)$bits >= 0 && (int)$bits <= $max;
    }
}

final class CurlHttpClient implements HttpClient
{
    private const int IMPERSONATE_OPT = 10240;
    private const int CURLE_HTTP2 = 16;
    private const int CURLE_HTTP2_STREAM = 92;
    private const array PROXY_BLOCKED_TLDS = ['localhost', 'local', 'localdomain', 'internal', 'intranet', 'private', 'lan', 'home', 'corp', 'test', 'invalid', 'arpa'];

    /**
     * Reads a mixed config value as int.
     */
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
        if (is_bool($value) === true) {
            return $value === true ? 1 : 0;
        }
        return $default;
    }

    /**
     * Reads a mixed config value as float.
     */
    private static function toFloat(mixed $value, float $default): float
    {
        if (is_float($value) === true) {
            return $value;
        }
        if (is_int($value) === true) {
            return (float) $value;
        }
        if (is_string($value) === true && is_numeric($value) === true) {
            return (float) $value;
        }
        return $default;
    }

    /**
     * Reads a mixed scalar as string (non-scalar values become '').
     */
    private static function scalarToString(mixed $value): string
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
        return '';
    }

    /**
     * Normalizes caller-supplied cURL options to integer keys.
     * Non-numeric string keys are skipped instead of collapsing to 0.
     *
     * @return array<int, mixed>
     */
    private static function normalizeCurlOptions(mixed $options): array
    {
        if (is_array($options) === false) {
            return [];
        }

        $normalized = [];
        foreach ($options as $key => $value) {
            if (is_int($key) === true) {
                $normalized[$key] = $value;
            } elseif (is_numeric($key) === true) {
                $normalized[(int) $key] = $value;
            }
        }

        return $normalized;
    }

    /**
     * Gets the CURL_IMPERSONATE environment variable target.
     */
    public static function getImpersonateTarget(): ?string
    {
        $target = getenv('CURL_IMPERSONATE');
        if (is_string($target) === true && $target !== '') {
            return $target;
        }
        return null;
    }

    /**
     * Checks if the impersonate option is set to opt-out (empty or 'none').
     *
     * @param array<int, mixed> $curlOptions
     */
    private static function isOptOut(array $curlOptions): bool
    {
        if (array_key_exists(self::IMPERSONATE_OPT, $curlOptions) === false) {
            return false;
        }
        $explicit = strtolower(trim(self::scalarToString($curlOptions[self::IMPERSONATE_OPT])));
        return $explicit === '' || $explicit === 'none';
    }

    /**
     * Gets or creates the singleton IpResolver instance.
     */
    private static function ipResolver(): IpResolver
    {
        return IpResolver::fromEnvironment();
    }

    /**
     * Checks if SSRF protection is enabled.
     *
     * Accepts the usual boolean spellings (1/0, true/false, on/off, yes/no).
     * Missing, empty or unrecognised values keep the protection ON.
     */
    private static function isSsrfCheckEnabled(): bool
    {
        $value = getenv('HTTP_SSRF_CHECK');
        if ($value === false || trim($value) === '') {
            return true;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed ?? true;
    }

    /**
     * Maps HTTP_IP_RESOLVE (auto|v4|v6, also 4/6/ipv4/ipv6/whatever) to a
     * CURLOPT_IPRESOLVE value. Returns null for auto/unset/unknown so curl's
     * default (Happy Eyeballs across both families) is kept.
     */
    private static function ipResolveFromEnvironment(): ?int
    {
        $value = getenv('HTTP_IP_RESOLVE');
        if ($value === false) {
            return null;
        }
        $value = strtolower(trim($value));
        return match ($value) {
            'v4', '4', 'ipv4' => CURL_IPRESOLVE_V4,
            'v6', '6', 'ipv6' => CURL_IPRESOLVE_V6,
            default => null,
        };
    }

    /**
     * Reads HTTP_HAPPY_EYEBALLS_MS (milliseconds) clamped to [0, 5000].
     * Returns null when unset/empty/non-numeric so curl's default (200 ms) is
     * kept. 0 removes the head-start delay (parallel connect attempt).
     */
    private static function happyEyeballsFromEnvironment(): ?int
    {
        $value = getenv('HTTP_HAPPY_EYEBALLS_MS');
        if ($value === false || trim($value) === '') {
            return null;
        }
        if (is_numeric($value) === false) {
            return null;
        }
        return clamp((int) $value, 0, 5000);
    }

    /**
     * Parses an absolute URL into its security-relevant components.
     *
     * @return array{host: string, port: int, scheme: string, path: string, query: string}|null
     */
    private static function parseHttpUrl(string $url): ?array
    {
        $parts = parse_url(trim($url));
        if (is_array($parts) === false || isset($parts['scheme'], $parts['host']) === false) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        $host = strtolower($parts['host']);
        if (str_starts_with($host, '[') === true && str_ends_with($host, ']') === true) {
            $host = substr($host, 1, -1);
        }
        if ($host !== '' && str_starts_with($host, '.') === false) {
            $host = rtrim($host, '.');
        }
        if ($host === '') {
            return null;
        }

        return [
            'host' => $host,
            'port' => $parts['port'] ?? ($scheme === 'https' ? 443 : 80),
            'scheme' => $scheme,
            'path' => $parts['path'] ?? '/',
            'query' => $parts['query'] ?? '',
        ];
    }

    /**
     * SSRF-vets a URL and returns CURLOPT_RESOLVE pinning entries (empty for
     * IP literals, proxy mode, or HTTP_SSRF_CHECK=false). Throws \HttpException
     * when the target is blocked. Shared with the raw-cURL proxy fetchers so
     * every outbound request enforces the same policy.
     *
     * @return list<string>
     */
    public static function ssrfResolveEntries(string $url, bool $viaProxy = false): array
    {
        return self::buildResolveEntries($url, self::isSsrfCheckEnabled(), $viaProxy);
    }

    /**
     * Builds the CURLOPT_RESOLVE entries that pin a hostname to its DNS-cached, SSRF-vetted IP addresses.
     *
     * @return list<string> Zero or more CURLOPT_RESOLVE entry strings.
     */
    private static function buildResolveEntries(string $url, bool $ssrfCheck, bool $viaProxy = false): array
    {
        if ($ssrfCheck === false) {
            return [];
        }

        $parsed = self::parseHttpUrl($url);
        if ($parsed === null || $parsed['host'] === '') {
            return [];
        }

        $host = $parsed['host'];
        $port = $parsed['port'];

        if (str_starts_with($host, '.') === true) {
            throw new \HttpException(sprintf(
                'Access to %s is blocked: invalid hostname with a leading dot (SSRF protection)',
                $host
            ));
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::ipResolver()->isBlocked($host) === true) {
                throw new \HttpException(sprintf(
                    'Access to %s is blocked: the IP falls into a private or reserved range (SSRF protection)',
                    $host
                ));
            }
            return [];
        }

        if ($viaProxy === true) {
            $labels = explode('.', $host);
            $tld = $labels[count($labels) - 1];
            if (count($labels) < 2 || in_array($tld, self::PROXY_BLOCKED_TLDS, true) === true) {
                throw new \HttpException(sprintf(
                    'Access to %s is blocked: internal or single-label hostname via proxy (SSRF protection)',
                    $host
                ));
            }
            return [];
        }

        $ips = self::ipResolver()->resolve($host);
        if ($ips === []) {
            // Fail closed: an unresolvable host cannot be vetted, so refuse rather
            // than letting cURL resolve it unchecked. Escape hatch: HTTP_SSRF_CHECK=false.
            throw new \HttpException(sprintf(
                'Access to %s is blocked: the host could not be resolved for SSRF vetting (SSRF protection)',
                $host
            ));
        }

        $allowedIps = [];
        foreach ($ips as $ip) {
            if (self::ipResolver()->isAllowed($ip) === true) {
                $allowedIps[] = $ip;
            }
        }

        if ($allowedIps === []) {
            throw new \HttpException(sprintf(
                'Access to %s is blocked: the host resolves only to private or reserved IP ranges (SSRF protection)',
                $host
            ));
        }

        $addresses = [];
        foreach ($allowedIps as $ip) {
            $addresses[] = str_contains($ip, ':') === true ? '[' . $ip . ']' : $ip;
        }
        $list = implode(',', $addresses);

        return [
            sprintf('+%s:%d:%s', $host, $port, $list),
            sprintf('+%s.:%d:%s', $host, $port, $list),
        ];
    }

    /**
     * Returns the registrable domain (eTLD+1) of a host.
     *
     * Heuristic, NOT a full Public Suffix List: the last two labels are treated
     * as a public suffix when the TLD is a two-letter ccTLD and the second level
     * is a registry-like label (co/com/net/org/...). This is conservative — it
     * only ever requires MORE matching labels than the flat-TLD default, so it
     * cannot merge unrelated sites that the default would keep apart.
     *
     * @param string $host Lowercased hostname.
     * @return string|null The registrable domain, or null for IPs/edge cases.
     */
    private static function registrableDomain(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        $labels = explode('.', $host);
        $count = count($labels);
        if ($count < 2) {
            return null;
        }

        $suffixLength = 1;
        if ($count >= 3) {
            $tld = $labels[$count - 1];
            $secondLevel = $labels[$count - 2];
            $registryLabels = [
                'co', 'com', 'net', 'org', 'gov', 'gob', 'gouv', 'edu', 'ac',
                'go', 'or', 'ne', 'ad', 'nom', 'gen', 'firm', 'ind', 'web',
                'sch', 'asn', 'id', 'asso', 'ltd', 'plc', 'me', 'govt', 'muni',
                'idf', 're', 'pe', 'geek', 'maori', 'school', 'arts', 'rec',
                'info', 'biz', 'name', 'pro', 'mil', 'gv', 'coop', 'aero',
                'museum', 'travel', 'jobs', 'mobi', 'tel', 'asia', 'cat', 'post',
            ];
            if (strlen($tld) === 2 && in_array($secondLevel, $registryLabels, true) === true) {
                $suffixLength = 2;
            }
        }

        if ($count <= $suffixLength) {
            return $host;
        }

        return implode('.', array_slice($labels, -$suffixLength - 1));
    }

    /**
     * Resolves a relative or protocol-relative Location reference against the
     * original request URL per RFC 3986 section 5. Query/fragment are preserved.
     *
     * @param array{host: string, port: int, scheme: string, path: string, query: string} $base
     */
    private static function resolveReference(array $base, string $reference): string
    {
        $scheme = $base['scheme'];
        $host = $base['host'];
        $port = $base['port'];

        if (str_starts_with($reference, '?') === true) {
            return self::buildUrl($scheme, $host, $port, $base['path'] . $reference);
        }

        if (str_starts_with($reference, '#') === true) {
            $query = $base['query'] !== '' ? '?' . $base['query'] : '';
            return self::buildUrl($scheme, $host, $port, $base['path'] . $query . $reference);
        }

        // Protocol-relative: //host[:port]/path
        if (str_starts_with($reference, '//') === true) {
            $authorityAndRest = substr($reference, 2);
            $slashPos = strpos($authorityAndRest, '/');
            $authority = $slashPos === false ? $authorityAndRest : substr($authorityAndRest, 0, $slashPos);
            $rest = $slashPos === false ? '/' : substr($authorityAndRest, $slashPos);

            if (str_starts_with($authority, '[') === true) {
                $close = strpos($authority, ']');
                if ($close !== false) {
                    $host = substr($authority, 0, $close + 1);
                    $tail = substr($authority, $close + 1);
                    if (str_starts_with($tail, ':') === true && ctype_digit(substr($tail, 1)) === true) {
                        $port = (int) substr($tail, 1);
                    }
                } else {
                    $host = $authority;
                }
            } else {
                $colon = strrpos($authority, ':');
                if ($colon !== false && ctype_digit(substr($authority, $colon + 1)) === true) {
                    $host = substr($authority, 0, $colon);
                    $port = (int) substr($authority, $colon + 1);
                } else {
                    $host = $authority;
                }
            }

            return self::buildUrl($scheme, $host, $port, self::removeDotSegments($rest));
        }

        // Absolute-path reference: /path
        if (str_starts_with($reference, '/') === true) {
            return self::buildUrl($scheme, $host, $port, self::removeDotSegments($reference));
        }

        // Relative path: merge with the base directory (RFC 3986 5.3). A base
        // path ending in "/" is itself the directory; otherwise strip the last
        // segment. This fixes the old dirname() bug for directory-like bases.
        $basePath = $base['path'];
        if ($basePath === '' || str_ends_with($basePath, '/') === true) {
            $merged = $basePath . $reference;
        } else {
            $lastSlash = strrpos($basePath, '/');
            $merged = ($lastSlash === false ? '' : substr($basePath, 0, $lastSlash + 1)) . $reference;
        }
        if (str_starts_with($merged, '/') === false) {
            $merged = '/' . $merged;
        }

        return self::buildUrl($scheme, $host, $port, self::removeDotSegments($merged));
    }

    /**
     * RFC 3986 section 5.2.4: remove "." and ".." segments, preserving a trailing
     * slash and any query/fragment suffix.
     */
    private static function removeDotSegments(string $path): string
    {
        $suffix = '';
        $cut = strcspn($path, '?#');
        if ($cut < strlen($path)) {
            $suffix = substr($path, $cut);
            $path = substr($path, 0, $cut);
        }

        $input = $path;
        $output = '';
        while ($input !== '') {
            if (str_starts_with($input, '../') === true) {
                $input = substr($input, 3);
                continue;
            }
            if (str_starts_with($input, './') === true) {
                $input = substr($input, 2);
                continue;
            }
            if (str_starts_with($input, '/./') === true) {
                $input = '/' . substr($input, 3);
                continue;
            }
            if ($input === '/.') {
                $input = '/';
                continue;
            }
            if (str_starts_with($input, '/../') === true) {
                $input = '/' . substr($input, 4);
                $lastSlash = strrpos($output, '/');
                $output = $lastSlash === false ? '' : substr($output, 0, $lastSlash);
                continue;
            }
            if ($input === '/..') {
                $input = '/';
                $lastSlash = strrpos($output, '/');
                $output = $lastSlash === false ? '' : substr($output, 0, $lastSlash);
                continue;
            }
            if ($input === '.' || $input === '..') {
                $input = '';
                continue;
            }
            $nextSlash = str_starts_with($input, '/') === true ? strpos($input, '/', 1) : strpos($input, '/');
            $segEnd = $nextSlash === false ? strlen($input) : $nextSlash;
            $output .= substr($input, 0, $segEnd);
            $input = substr($input, $segEnd);
        }

        return $output . $suffix;
    }

    /**
     * Builds scheme://host[:port]/path, omitting the port ONLY when it is the
     * default for the scheme (http:80, https:443). IPv6 literals are bracketed.
     */
    private static function buildUrl(string $scheme, string $host, int $port, string $path): string
    {
        if (str_contains($host, ':') === true && str_starts_with($host, '[') === false) {
            $host = '[' . $host . ']';
        }
        $isDefaultPort = ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443);
        if ($isDefaultPort === true) {
            return sprintf('%s://%s%s', $scheme, $host, $path);
        }
        return sprintf('%s://%s:%d%s', $scheme, $host, $port, $path);
    }

    /**
     * Checks if two hosts belong to the same effective domain.
     *
     */
    private static function isSameEffectiveDomain(string $host1, string $host2): bool
    {
        if ($host1 === $host2) {
            return true;
        }

        if (str_ends_with($host1, '.' . $host2) === true || str_ends_with($host2, '.' . $host1) === true) {
            return true;
        }

        $domain1 = self::registrableDomain($host1);
        $domain2 = self::registrableDomain($host2);
        if ($domain1 !== null && $domain1 === $domain2) {
            return true;
        }

        return false;
    }

    /**
     * Adjusts the request config for a redirect hop.
     *
     * Method/body semantics per RFC 9110: 303 always becomes GET; 301/302 turn
     * POST into GET (the de-facto browser/curl behaviour); 307/308 preserve the
     * original method and body. Credentials are dropped when the hop crosses
     * to a different effective domain, whether they were supplied through the
     * headers array or through raw cURL options, so they never leak to an
     * unrelated site. Proxy credentials are kept: they authenticate against
     * the proxy, not against the redirect target.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function prepareRedirectConfig(array $config, int $statusCode, string $fromHost, string $toHost): array
    {
        $curlOptions = self::normalizeCurlOptions($config['curl_options'] ?? []);

        $isPost = ($curlOptions[CURLOPT_POST] ?? false) === true
            || isset($curlOptions[CURLOPT_POSTFIELDS]) === true
            || strtoupper(self::scalarToString($curlOptions[CURLOPT_CUSTOMREQUEST] ?? '')) === 'POST';

        if ($statusCode === 303 || (($statusCode === 301 || $statusCode === 302) && $isPost === true)) {
            unset($curlOptions[CURLOPT_POST], $curlOptions[CURLOPT_POSTFIELDS], $curlOptions[CURLOPT_CUSTOMREQUEST]);
            $curlOptions[CURLOPT_HTTPGET] = true;
        }

        if (self::isSameEffectiveDomain($fromHost, $toHost) === false) {
            $sensitive = ['authorization', 'cookie', 'proxy-authorization', 'x-api-key'];

            $headers = $config['headers'] ?? [];
            if (is_array($headers) === true) {
                $filtered = [];
                foreach ($headers as $name => $value) {
                    if (in_array(strtolower((string) $name), $sensitive, true) === true) {
                        continue;
                    }
                    $filtered[$name] = $value;
                }
                $config['headers'] = $filtered;
            }

            unset(
                $curlOptions[CURLOPT_USERPWD],
                $curlOptions[CURLOPT_HTTPAUTH],
                $curlOptions[CURLOPT_COOKIE],
                $curlOptions[CURLOPT_COOKIEFILE]
            );

            if (isset($curlOptions[CURLOPT_HTTPHEADER]) === true && is_array($curlOptions[CURLOPT_HTTPHEADER]) === true) {
                $filteredHeaders = [];
                foreach ($curlOptions[CURLOPT_HTTPHEADER] as $line) {
                    $name = strtolower(trim(explode(':', self::scalarToString($line), 2)[0]));
                    if (in_array($name, $sensitive, true) === true) {
                        continue;
                    }
                    $filteredHeaders[] = $line;
                }
                $curlOptions[CURLOPT_HTTPHEADER] = $filteredHeaders;
            }
        }

        $config['curl_options'] = $curlOptions;

        return $config;
    }

    /**
     * Performs an HTTP request with SSRF protection and retry logic.
     *
     * @param array<string, mixed> $config
     */
    public function request(string $url, array $config = []): Response
    {
        if ($url === '') {
            // Permanent configuration/programming error, not a transient timeout.
            // An explicit code keeps this out of the code-0 transport heuristic
            // in httpStatusFromException().
            throw new \HttpException('URL cannot be empty', 500);
        }

        $ssrfCheck = $config['ssrf_check'] ?? null;
        $ssrfCheck ??= self::isSsrfCheckEnabled();

        $callerOptions = self::normalizeCurlOptions($config['curl_options'] ?? []);
        $viaProxy = self::scalarToString($callerOptions[CURLOPT_PROXY] ?? '') !== '';
        $resolveEntries = self::buildResolveEntries($url, $ssrfCheck === true, $viaProxy);

        $optOutRequested = self::isOptOut($callerOptions);
        $savedEnv = null;
        if ($optOutRequested === true && getenv('CURL_IMPERSONATE') !== false) {
            $savedEnv = (string)getenv('CURL_IMPERSONATE');
            putenv('CURL_IMPERSONATE');
        }

        try {
            return $this->doRequest($url, $config, $resolveEntries, $optOutRequested);
        } finally {
            if ($savedEnv !== null) {
                putenv('CURL_IMPERSONATE=' . $savedEnv);
            }
        }
    }

    /**
     * Creates a fresh cURL handle with all options applied atomically.
     *
     * A new handle per attempt is required: curl-impersonate reads the
     * CURL_IMPERSONATE environment variable only inside curl_easy_init(),
     * so a recycled handle would silently lose the browser fingerprint.
     * The handle is released by dropping its last reference; the callbacks
     * registered below must never capture the handle itself, otherwise a
     * reference cycle would defer the close until the cycle collector runs.
     *
     * @param array<int, mixed> $options
     */
    private function createHandle(string $url, array $options): \CurlHandle
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \HttpException('Failed to initialize cURL');
        }
        try {
            $optionsApplied = curl_setopt_array($ch, $options);
        } catch (\ValueError $e) {
            unset($ch);
            throw new \HttpException(sprintf('Invalid cURL option for %s: %s', $url, $e->getMessage()), 500);
        }
        if ($optionsApplied === false) {
            unset($ch);
            throw new \HttpException('Failed to set cURL options: tried to set an illegal curl option');
        }
        return $ch;
    }

    /**
     * Computes the wall-clock deadline imposed by PHP-FPM's
     * request_terminate_timeout, anchored at the actual request start time.
     *
     * Every getContents() call inside one bridge request shares this budget,
     * so a sequence of slow upstream calls cannot outlive the FPM worker and
     * end in a SIGTERM 502. Returns null outside FPM (CLI), where no such
     * limit exists. The budget itself is derived from
     * FeedDeadline::hardBudgetSeconds() so the HTTP client and the feed
     * generation path can never disagree about it.
     */
    private static function fpmWallClockDeadline(): ?float
    {
        $requestTime = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        if (is_float($requestTime) === false && is_int($requestTime) === false) {
            return null;
        }

        return (float) $requestTime + FeedDeadline::hardBudgetSeconds();
    }

    /**
     * Internal method that performs the actual cURL request with retry logic.
     *
     * @param array<string, mixed> $config
     * @param list<string> $resolveEntries
     */
    private function doRequest(
        string $url,
        array $config,
        array $resolveEntries,
        bool $optOutRequested
    ): Response {
        $callerOptions = self::normalizeCurlOptions($config['curl_options'] ?? []);
        $config['curl_options'] = $callerOptions;

        $defaultConfig = [
            'useragent'             => null,
            'timeout'               => 5,
            'connect_timeout'       => null,
            'headers'               => [],
            'curl_options'          => [],
            'if_not_modified_since' => null,
            'if_modified_since'     => null,
            'if_unmodified_since'   => null,
            'last_modified'         => null,
            'retries'               => 2,
            'max_filesize'          => null,
            'max_redirections'      => 5,
            'ssrf_check'            => null,
        ];

        $config = array_merge($defaultConfig, $config);

        // Resolve the mixed config scalars once, then reuse the typed locals.
        $timeoutSeconds = self::toInt($config['timeout'], 5);
        $retryCount = max(0, self::toInt($config['retries'], 2));
        $connectTimeout = self::toInt($config['connect_timeout'], min(10, intdiv($timeoutSeconds, 2)));

        $budget = ($timeoutSeconds * (1 + $retryCount)) * 1.35;

        $maxExec = (int)ini_get('max_execution_time');
        if ($maxExec > 0) {
            $budget = min($budget, max(1.0, $maxExec - 2.0));
        }

        $deadline = self::toFloat($config['_deadline'] ?? null, microtime(true) + $budget);

        $wallClockDeadline = self::fpmWallClockDeadline();
        if ($wallClockDeadline !== null) {
            $deadline = min($deadline, $wallClockDeadline);
        }

        $feedDeadline = FeedDeadline::deadline();
        if ($feedDeadline !== null) {
            $deadline = min($deadline, $feedDeadline);
        }

        $httpHeaders = [];
        $configHeaders = $config['headers'];
        if (is_array($configHeaders) === true) {
            foreach ($configHeaders as $name => $value) {
                $httpHeaders[] = sprintf('%s: %s', (string)$name, self::scalarToString($value));
            }
        }

        $impersonate = self::getImpersonateTarget();

        $curlOptions = [
            CURLOPT_HEADER              => false,
            CURLOPT_HTTPHEADER          => $httpHeaders,
            CURLOPT_RETURNTRANSFER      => true,
            CURLOPT_TIMEOUT             => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT      => $connectTimeout,
            CURLOPT_NOSIGNAL            => true,
            // Advertise and transparently decode all supported content encodings.
            // Callers may override via curl_options; this is the safe default.
            CURLOPT_ENCODING            => '',
        ];

        $configuredUa = $config['useragent'];
        if (
            (is_string($configuredUa) === true && $configuredUa !== '')
            && ($impersonate === null || $optOutRequested === true)
        ) {
            $curlOptions[CURLOPT_USERAGENT] = $configuredUa;
        }

        if ($config['if_not_modified_since'] !== null) {
            $curlOptions[CURLOPT_TIMEVALUE] = self::toInt($config['if_not_modified_since'], 0);
            $curlOptions[CURLOPT_TIMECONDITION] = CURL_TIMECOND_IFMODSINCE;
        } elseif ($config['if_modified_since'] !== null) {
            $curlOptions[CURLOPT_TIMEVALUE] = self::toInt($config['if_modified_since'], 0);
            $curlOptions[CURLOPT_TIMECONDITION] = CURL_TIMECOND_IFMODSINCE;
        } elseif ($config['if_unmodified_since'] !== null) {
            $curlOptions[CURLOPT_TIMEVALUE] = self::toInt($config['if_unmodified_since'], 0);
            $curlOptions[CURLOPT_TIMECONDITION] = CURL_TIMECOND_IFUNMODSINCE;
        } elseif ($config['last_modified'] !== null) {
            $curlOptions[CURLOPT_TIMEVALUE] = self::toInt($config['last_modified'], 0);
            $curlOptions[CURLOPT_TIMECONDITION] = CURL_TIMECOND_LASTMOD;
        }

        // Decompression-bomb protection: HTTP_MAX_FILESIZE (bytes, set by
        // getContents() from the env var in MiB) limits the DECODED body.
        // curl transparently decodes when ENCODING='', so this counts bytes
        // after gzip/brotli/zstd expansion. Two mechanisms, one choke point:
        //   1. CURLOPT_MAXFILESIZE + XFERINFOFUNCTION abort early on the
        //      compressed stream (cheap pre-decode exit).
        //   2. CURLOPT_WRITEFUNCTION accumulates the decoded body and aborts
        //      the transfer the moment the decoded length exceeds the limit,
        //      returning 0 -> CURLE_WRITE_ERROR. Both are re-forced after the
        //      caller-merge loop, so a rogue caller option cannot bypass them.
        $maxFilesize = null;
        if ($config['max_filesize'] !== null) {
            $maxFilesize = self::toInt($config['max_filesize'], 0);
            if ($maxFilesize <= 0) {
                $maxFilesize = null;
            }
        }

        foreach ($callerOptions as $option => $value) {
            if ($option === self::IMPERSONATE_OPT) {
                continue;
            }
            $curlOptions[$option] = $value;
        }

        // Redirects are followed manually below; caller options must not re-enable them.
        $curlOptions[CURLOPT_FOLLOWLOCATION] = false;
        $curlOptions[CURLOPT_MAXREDIRS] = 0;

        // Scheme allowlist and target URL are security invariants: a caller option
        // must not widen protocols or retarget the SSRF-vetted URL (file://, gopher://,
        // unix sockets such as a mounted docker.sock, ...). PREREQ already guards the
        // connected IP; this closes the non-connecting / retarget paths.
        $curlOptions[CURLOPT_PROTOCOLS_STR] = 'http,https';
        $curlOptions[CURLOPT_REDIR_PROTOCOLS_STR] = 'http,https';
        unset($curlOptions[CURLOPT_URL], $curlOptions[CURLOPT_UNIX_SOCKET_PATH], $curlOptions[CURLOPT_ABSTRACT_UNIX_SOCKET]);

        if ($resolveEntries !== []) {
            $curlOptions[CURLOPT_RESOLVE] = $resolveEntries;
        }

        // (A) Optional egress address-family preference and Happy Eyeballs
        // tuning. Caller-supplied curl options always win; unset/invalid env
        // keeps the curl defaults. With a forced family curl itself ignores
        // pinned addresses of the other family.
        if (array_key_exists(CURLOPT_IPRESOLVE, $curlOptions) === false) {
            $ipResolve = self::ipResolveFromEnvironment();
            if ($ipResolve !== null) {
                $curlOptions[CURLOPT_IPRESOLVE] = $ipResolve;
            }
        }
        if (array_key_exists(CURLOPT_HAPPY_EYEBALLS_TIMEOUT_MS, $curlOptions) === false) {
            $happyEyeballsMs = self::happyEyeballsFromEnvironment();
            if ($happyEyeballsMs !== null) {
                $curlOptions[CURLOPT_HAPPY_EYEBALLS_TIMEOUT_MS] = $happyEyeballsMs;
            }
        }

        /** @var array<string, list<string>> $responseHeaders */
        $responseHeaders = [];
        $headerCallback = function (\CurlHandle $ch, string $rawHeader) use (&$responseHeaders): int {
            $len = strlen($rawHeader);
            if ($rawHeader === "\r\n") {
                return $len;
            }
            if (preg_match('#^HTTP/(2|1\.1|1\.0)#', $rawHeader) === 1) {
                return $len;
            }
            $header = explode(':', $rawHeader, 2);
            if (count($header) !== 2) {
                return $len;
            }
            $name = mb_strtolower(trim($header[0]));
            $value = trim($header[1]);
            if (isset($responseHeaders[$name]) === false) {
                $responseHeaders[$name] = [];
            }
            $responseHeaders[$name][] = $value;
            return $len;
        };

        // Force the choke-point write callback AFTER the caller-merge loop so
        // a rogue caller option cannot bypass the size limit.
        $bufferedBody = '';
        $limitTripped = false;
        $writeCallback = function (\CurlHandle $ch, string $data) use (&$bufferedBody, &$limitTripped, $maxFilesize): int {
            $bufferedBody .= $data;
            if ($maxFilesize !== null && strlen($bufferedBody) > $maxFilesize) {
                $limitTripped = true;
                // Returning 0 (instead of expected length) aborts the transfer
                // and surfaces as CURLE_WRITE_ERROR (23) in curl_errno().
                return 0;
            }
            return strlen($data);
        };
        $curlOptions[CURLOPT_WRITEFUNCTION] = $writeCallback;
        // Re-force the pre-decode early-out so a caller override cannot disable it.
        if ($maxFilesize !== null) {
            $curlOptions[CURLOPT_MAXFILESIZE] = $maxFilesize;
            $curlOptions[CURLOPT_NOPROGRESS] = false;
            $curlOptions[CURLOPT_XFERINFOFUNCTION] = (static fn(\CurlHandle $ch, int $downloadSize, int $downloaded, int $uploadSize, int $uploaded): int => $downloaded > $maxFilesize ? 1 : 0);
        }
        // Force transparent decoding so the write callback sees decoded bytes.
        $curlOptions[CURLOPT_ENCODING] = '';

        // (B) Belt-and-suspenders SSRF invariant: even if DNS changed between
        // vetting and connect (rebinding), or a code path skipped pinning, never
        // send a single byte to a blocked IP. Fires after the connection is
        // established, before the request, for every transfer. Direct requests
        // only: with a proxy the primary IP is the proxy's own (internal by
        // design). Installed after the caller-merge so it cannot be overridden.
        $ssrfEnabled = ($config['ssrf_check'] ?? self::isSsrfCheckEnabled()) === true;
        $viaProxy = self::scalarToString($curlOptions[CURLOPT_PROXY] ?? '') !== '';
        if ($ssrfEnabled === true && $viaProxy === false && defined('CURLOPT_PREREQFUNCTION') === true) {
            $curlOptions[CURLOPT_PREREQFUNCTION] = static function (\CurlHandle $ch, string $connPrimaryIp): int {
                if (IpResolver::fromEnvironment()->isBlocked($connPrimaryIp) === true) {
                    return CURL_PREREQFUNC_ABORT;
                }
                return CURL_PREREQFUNC_OK;
            };
        }

        $maxAttempts = 1 + $retryCount;
        $lastError = '';
        $lastErrno = 0;
        $success = false;

        $transientErrnos = [
            CURLE_COULDNT_CONNECT,
            CURLE_RECV_ERROR,
            CURLE_SEND_ERROR,
            CURLE_GOT_NOTHING,
            CURLE_PARTIAL_FILE,
            CURLE_SSL_CONNECT_ERROR,
            self::CURLE_HTTP2,
            self::CURLE_HTTP2_STREAM,
        ];

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $remaining = $deadline - microtime(true);
            if ($remaining < 1) {
                if ($attempt === 1) {
                    throw new \HttpException(sprintf(
                        'Refusing to request %s: no time left within the request deadline',
                        $url
                    ));
                }
                break;
            }
            $effectiveTimeout = self::toInt($curlOptions[CURLOPT_TIMEOUT], $timeoutSeconds);
            $attemptTimeout = $effectiveTimeout > 0 ? min($effectiveTimeout, (int) ceil($remaining)) : (int) ceil($remaining);
            // Honour a caller-supplied CURLOPT_CONNECTTIMEOUT override if present.
            $effectiveConnectTimeout = self::toInt($curlOptions[CURLOPT_CONNECTTIMEOUT] ?? $connectTimeout, $connectTimeout);
            $attemptConnectTimeout = min(
                $effectiveConnectTimeout,
                max(1, $attemptTimeout - 1)
            );

            $attemptOptions = $curlOptions;
            $attemptOptions[CURLOPT_TIMEOUT] = $attemptTimeout;
            $attemptOptions[CURLOPT_CONNECTTIMEOUT] = $attemptConnectTimeout;
            $attemptOptions[CURLOPT_TIMEOUT_MS] = max(500, (int)round(min($remaining, $attemptTimeout) * 1000));
            $attemptOptions[CURLOPT_CONNECTTIMEOUT_MS] = max(500, $attemptConnectTimeout * 1000);
            $attemptOptions[CURLOPT_HEADERFUNCTION] = $headerCallback;

            $responseHeaders = [];
            $bufferedBody = '';
            $limitTripped = false;
            $ch = $this->createHandle($url, $attemptOptions);
            // With CURLOPT_WRITEFUNCTION installed, curl_exec() returns true
            // on success (the body lives in $bufferedBody) and false on error.
            $execResult = curl_exec($ch);
            $statusCode = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $lastError = curl_error($ch);
            $lastErrno = curl_errno($ch);
            unset($ch);

            if ($execResult === true) {
                $success = true;
                break;
            }

            if ($lastErrno === CURLE_WRITE_ERROR) {
                // Deterministic abort from our write callback: no point retrying.
                break;
            }

            if (
                in_array($lastErrno, [
                    CURLE_SSL_CERTPROBLEM,
                    CURLE_SSL_CIPHER,
                    CURLE_BAD_CONTENT_ENCODING,
                    CURLE_URL_MALFORMAT,
                    CURLE_COULDNT_RESOLVE_HOST,
                    CURLE_OPERATION_TIMEDOUT,
                    CURLE_ABORTED_BY_CALLBACK,
                    CURLE_FILESIZE_EXCEEDED,
                ], true) === true
            ) {
                break;
            }

            if ($attempt >= $maxAttempts) {
                break;
            }

            $isTransient = in_array($lastErrno, $transientErrnos, true) === true;

            $remainingUs = (int)(($deadline - microtime(true)) * 1_000_000);
            if ($remainingUs < 1_000_000) {
                break;
            }
            if ($isTransient === true) {
                $delayUs = clamp($remainingUs - 1_000_000, 0, 200_000);
                if ($delayUs <= 0) {
                    $delayUs = 1;
                }
            } else {
                $delayUs = min(
                    (2 ** ($attempt - 1)) * 300_000 + mt_rand(0, 200_000),
                    max(0, $remainingUs - 1_000_000)
                );
                if ($delayUs <= 0) {
                    break;
                }
            }
            usleep($delayUs);
        }

        if ($success === false) {
            if ($lastErrno === CURLE_WRITE_ERROR) {
                if ($limitTripped === true && $maxFilesize !== null) {
                    throw new \HttpException(sprintf(
                        'Response body for %s exceeds HTTP_MAX_FILESIZE limit (%d bytes after content decoding)',
                        $url,
                        $maxFilesize
                    ));
                }
                throw new \HttpException(sprintf(
                    'Failed to buffer response body for %s (cURL write callback error)',
                    $url
                ));
            }
            throw new \HttpException(sprintf(
                'cURL error %d: %s (see https://curl.se/libcurl/c/libcurl-errors.html) for %s',
                $lastErrno,
                $lastError,
                $url
            ));
        }

        if ($statusCode >= 300 && $statusCode < 400 && $statusCode !== 304) {
            /** @var array<string, list<string>> $responseHeaders */
            $locationHeaders = $responseHeaders['location'] ?? [];
            $location = count($locationHeaders) > 0 ? $locationHeaders[count($locationHeaders) - 1] : 'unknown';
            $originalParsed = self::parseHttpUrl($url);

            if ($originalParsed === null || $location === 'unknown') {
                return new Response($bufferedBody, $statusCode, $responseHeaders);
            }

            if (preg_match('#^[a-z][a-z0-9+\-.]*://#i', $location) === 0) {
                $location = self::resolveReference($originalParsed, $location);
            }

            $redirectParsed = self::parseHttpUrl($location);

            if ($redirectParsed === null) {
                throw new \HttpException(sprintf(
                    'Refusing to follow invalid redirect to %s for %s (SSRF protection: unsupported redirect target)',
                    $location,
                    $url
                ));
            }

            $maxRedirects = max(0, self::toInt($config['max_redirections'], 5));
            $redirectCount = self::toInt($config['_redirect_count'] ?? 0, 0);
            if ($redirectCount >= $maxRedirects) {
                throw new \HttpException(sprintf(
                    'Too many redirects for %s (SSRF protection: redirect loop detected)',
                    $url
                ));
            }

            $config['_redirect_count'] = $redirectCount + 1;
            $config['_deadline'] = $deadline;
            $config = self::prepareRedirectConfig($config, $statusCode, $originalParsed['host'], $redirectParsed['host']);

            return $this->request($location, $config);
        }

        return new Response($bufferedBody, $statusCode, $responseHeaders);
    }
}

final class Request
{
    /**
     * @var array<string, mixed>
     */
    private array $get;

    /**
     * @var array<string, mixed>
     */
    private array $server;

    /**
     * @var array<string, mixed>
     */
    private array $attributes;

    private function __construct()
    {
    }

    /**
     * Creates a Request from PHP superglobals.
     */
    public static function fromGlobals(): self
    {
        $self = new self();
        $self->get = $_GET;
        $self->server = $_SERVER;
        $self->attributes = [];
        return $self;
    }

    /**
     * Creates a Request from CLI arguments.
     *
     * @param array<int|string, mixed> $cliArgs
     */
    public static function fromCli(array $cliArgs): self
    {
        $self = new self();
        $get = [];
        foreach ($cliArgs as $key => $value) {
            // Note: PHP coerces numeric-string keys back to integers, so positional
            // CLI args end up with int keys. Lookups via get('0') still match because
            // PHP coerces numeric string offsets, so this is transparent to callers.
            $get[(string) $key] = $value;
        }
        $self->get = $get;
        $self->server = [];
        $self->attributes = [];
        return $self;
    }

    /**
     * Gets a GET parameter value.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->get[$key] ?? $default;
    }

    /**
     * Gets a SERVER parameter value.
     */
    public function server(string $key, ?string $default = null): ?string
    {
        $value = $this->server[$key] ?? $default;
        return is_string($value) === true ? $value : $default;
    }

    /**
     * Sets an attribute on this Request and returns it.
     *
     * The Request instance is shared across the middleware chain and the
     * action, so attributes set by the action (e.g. the resolved cache TTL
     * in DisplayAction) are visible to middlewares on the way back out.
     */
    public function withAttribute(string $name, mixed $value = true): self
    {
        $this->attributes[$name] = $value;
        return $this;
    }

    /**
     * Gets an attribute value.
     */
    public function getAttribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    /**
     * Returns all GET parameters as an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->get;
    }

    /**
     * Returns GET parameters normalized for cache keying: authentication and
     * routing keys are removed, cache-buster (_) and _error_time never affect
     * the key, and _cache_timeout participates only when CACHE_CUSTOM_TIMEOUT
     * is enabled. Keys are sorted for a stable representation.
     *
     * @return array<string, mixed>
     */
    public function getCacheableParams(): array
    {
        $params = $this->get;
        unset($params['token'], $params['action'], $params['_'], $params['_error_time']);

        $customTimeoutEnabled = filter_var(getenv('CACHE_CUSTOM_TIMEOUT'), FILTER_VALIDATE_BOOLEAN);
        if ($customTimeoutEnabled === false) {
            unset($params['_cache_timeout']);
        }

        ksort($params);
        return $params;
    }

    /**
     * Builds the HTTP response cache key, scoped to the effective host so a
     * spoofed Host header can never poison another host's cached feed.
     */
    public function getCacheKey(): string
    {
        $params = $this->getCacheableParams();
        $encoded = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return 'http_' . $this->getCacheHost() . '_' . ($encoded === false ? '{}' : $encoded);
    }

    /**
     * Builds the bridge data cache key (format-independent), host-scoped.
     */
    public function getDataCacheKey(): string
    {
        $params = $this->getCacheableParams();
        unset($params['format']);
        $encoded = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return 'data_' . $this->getCacheHost() . '_' . ($encoded === false ? '{}' : $encoded);
    }

    /**
     * Effective host for cache scoping: the configured DOMAIN when present,
     * otherwise the request Host. Lowercased and trimmed.
     */
    private function getCacheHost(): string
    {
        $domain = getenv('DOMAIN');
        if (is_string($domain) === true && $domain !== '') {
            $host = parse_url($domain, PHP_URL_HOST);
            if (is_string($host) === true && $host !== '') {
                return strtolower($host);
            }
        }
        $host = $this->server('HTTP_HOST', $this->server('SERVER_NAME', 'localhost'));
        return strtolower(trim($host ?? 'localhost'));
    }
}

final class Response
{
    public const array STATUS_CODES = [
        // Informational
        100 => 'Continue',
        101 => 'Switching Protocols',
        102 => 'Processing',
        103 => 'Early Hints',

        // Success
        200 => 'OK',
        201 => 'Created',
        202 => 'Accepted',
        203 => 'Non-Authoritative Information',
        204 => 'No Content',
        205 => 'Reset Content',
        206 => 'Partial Content',
        207 => 'Multi-Status',
        208 => 'Already Reported',
        226 => 'IM Used',

        // Redirection
        300 => 'Multiple Choices',
        301 => 'Moved Permanently',
        302 => 'Found',
        303 => 'See Other',
        304 => 'Not Modified',
        305 => 'Use Proxy',
        306 => '(Unused)',
        307 => 'Temporary Redirect',
        308 => 'Permanent Redirect',

        // Client errors
        400 => 'Bad Request',
        401 => 'Unauthorized',
        402 => 'Payment Required',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        406 => 'Not Acceptable',
        407 => 'Proxy Authentication Required',
        408 => 'Request Timeout',
        409 => 'Conflict',
        410 => 'Gone',
        411 => 'Length Required',
        412 => 'Precondition Failed',
        413 => 'Content Too Large',
        414 => 'URI Too Long',
        415 => 'Unsupported Media Type',
        416 => 'Range Not Satisfiable',
        417 => 'Expectation Failed',
        418 => "I'm a teapot",
        421 => 'Misdirected Request',
        422 => 'Unprocessable Content',
        423 => 'Locked',
        424 => 'Failed Dependency',
        425 => 'Too Early',
        426 => 'Upgrade Required',
        428 => 'Precondition Required',
        429 => 'Too Many Requests',
        431 => 'Request Header Fields Too Large',
        451 => 'Unavailable For Legal Reasons',

        // Server errors
        500 => 'Internal Server Error',
        501 => 'Not Implemented',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
        504 => 'Gateway Timeout',
        505 => 'HTTP Version Not Supported',
        506 => 'Variant Also Negotiates',
        507 => 'Insufficient Storage',
        508 => 'Loop Detected',
        510 => 'Not Extended',
        511 => 'Network Authentication Required',
    ];

    private string $body;
    private int $code;

    /**
     * @var array<string, list<string>>
     */
    private array $headers = [];

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(string $body = '', int $code = 200, array $headers = [])
    {
        $this->body = $body;
        $this->code = $code;

        foreach ($headers as $name => $value) {
            $normalizedName = mb_strtolower($name);
            if (isset($this->headers[$normalizedName]) === false) {
                $this->headers[$normalizedName] = [];
            }
            if (is_string($value) === true) {
                $this->headers[$normalizedName][] = $value;
            } else {
                foreach ($value as $v) {
                    $this->headers[$normalizedName][] = $v;
                }
            }
        }

        // Responses built from HTML templates (error/exception pages) never
        // carried an explicit content-type. Without it the client has to
        // guess: browsers sniff the body and feed readers such as FreshRSS
        // may treat the error page as a malformed feed instead of showing
        // the user the details page. Sniff here once, centrally, so every
        // code path (actions, middlewares, cached copies) benefits.
        if ($this->getHeader('content-type') === null) {
            $sniffed = self::sniffContentType($body);
            if ($sniffed !== null) {
                $this->headers[mb_strtolower($sniffed[0])] = [$sniffed[1]];
            }
        }
    }

    /**
     * Detects the media type of a response body by its leading markup.
     *
     * Only looks at the first non-whitespace bytes, so plain-text error
     * messages keep their default handling (no header added).
     *
     * @return array{0: string, 1: string}|null [header name, header value]
     */
    private static function sniffContentType(string $body): ?array
    {
        $trimmed = ltrim($body);
        if ($trimmed === '') {
            return null;
        }

        if (
            str_starts_with($trimmed, '<!DOCTYPE html>') === true
            || str_starts_with($trimmed, '<html') === true
            || str_starts_with($trimmed, '<head') === true
            || str_starts_with($trimmed, '<div class="error"') === true
        ) {
            return ['content-type', 'text/html; charset=UTF-8'];
        }

        if (str_starts_with($trimmed, '<?xml') === true) {
            // XML-based feed formats (RSS/Atom/MRSS)
            return ['content-type', 'application/rss+xml; charset=UTF-8'];
        }

        return null;
    }

    /**
     * Gets the response body.
     */
    public function getBody(): string
    {
        return $this->body;
    }

    /**
     * Gets the HTTP status code.
     */
    public function getCode(): int
    {
        return $this->code;
    }

    /**
     * Gets the HTTP status line text.
     */
    public function getStatusLine(): string
    {
        return self::STATUS_CODES[$this->code] ?? '';
    }

    /**
     * Gets all response headers.
     *
     * @return array<string, list<string>>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * Gets a specific header value.
     *
     * @template A of bool
     * @param A $all
     * @return (A is true ? list<string>|null : string|null)
     */
    public function getHeader(string $name, bool $all = false): string|array|null
    {
        $name = mb_strtolower($name);
        $header = $this->headers[$name] ?? null;
        if ($header === null) {
            return null;
        }
        if ($all === true) {
            return $header;
        }
        $last = end($header);
        return is_string($last) === true ? $last : null;
    }

    /**
     * Returns a new Response with a modified header.
     */
    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[mb_strtolower($name)] = [$value];
        return $clone;
    }

    /**
     * Returns a new Response without the given header.
     */
    public function withoutHeader(string $name): self
    {
        $clone = clone $this;
        unset($clone->headers[mb_strtolower($name)]);
        return $clone;
    }

    /**
     * Returns a new Response with a modified body.
     */
    public function withBody(string $body): self
    {
        $clone = clone $this;
        $clone->body = $body;
        return $clone;
    }

    /**
     * Sends the response to the client.
     */
    public function send(): void
    {
        http_response_code($this->code);
        foreach ($this->headers as $name => $values) {
            $replace = true;
            foreach ($values as $value) {
                header(sprintf('%s: %s', $name, $value), $replace);
                $replace = false;
            }
        }
        echo $this->body;
    }
}

/**
 * Per-request wall-clock budget for feed generation.
 *
 * Two budgets share the same anchor (the actual request start time):
 *  - client budget (FEED_TIMEOUT): bounds warm regeneration and every
 *    single-flight wait, so a feed reader such as FreshRSS (20s timeout)
 *    always receives a response (fresh or stale) within its own window;
 *  - hard budget (PHP_FPM_REQUEST_TERMINATE_TIMEOUT minus a reserve):
 *    bounds cold generation, letting the worker finish and populate the
 *    cache even after the client disconnected, so the next poll is warm.
 *
 * State is static and therefore per-request: PHP-FPM resets userland static
 * properties between requests, so nothing leaks from one feed into the next.
 * begin() must still be called once per display request to arm the budgets;
 * without it deadline() returns null and the HTTP client falls back to its
 * own timeouts, which is the intended behaviour for CLI and non-feed actions.
 */
final class FeedDeadline
{
    public const int DEFAULT_TERMINATE_TIMEOUT = 90;
    public const int TERMINATE_RESERVE = 5;

    private static ?float $clientUntil = null;
    private static ?float $hardUntil = null;
    private static bool $useHard = false;

    /**
     * Seconds available to a request before PHP-FPM would terminate it,
     * with a reserve for rendering and writing the cache. Single source of
     * truth for both the feed generation path and the HTTP client.
     */
    public static function hardBudgetSeconds(): int
    {
        $terminateRaw = getenv('PHP_FPM_REQUEST_TERMINATE_TIMEOUT');
        $terminate = ($terminateRaw !== false && $terminateRaw !== '' && (int) $terminateRaw > 0) ? (int) $terminateRaw : self::DEFAULT_TERMINATE_TIMEOUT;

        return max(1, $terminate - self::TERMINATE_RESERVE);
    }

    /**
     * Initialises both budgets for the current request.
     */
    public static function begin(int $clientSeconds): void
    {
        $start = self::requestStart();
        self::$clientUntil = $start + max(1, $clientSeconds);
        self::$hardUntil = $start + self::hardBudgetSeconds();
        self::$useHard = false;
    }

    /**
     * Switches the active generation budget to the hard (FPM) budget.
     * Used for cold generation where no stale fallback exists.
     */
    public static function useHardBudget(): void
    {
        self::$useHard = true;
    }

    /**
     * Absolute deadline the HTTP client must not exceed, or null when inactive.
     */
    public static function deadline(): ?float
    {
        if (self::$clientUntil === null) {
            return null;
        }
        return self::$useHard === true ? self::$hardUntil : self::$clientUntil;
    }

    /**
     * Seconds left in the client budget, floored at zero.
     * Returns a large value when no budget was started (CLI / non-feed paths).
     */
    public static function clientRemaining(): float
    {
        if (self::$clientUntil === null) {
            return 3600.0;
        }
        return max(0.0, self::$clientUntil - microtime(true));
    }

    /**
     * Whether a feed budget is active for this request.
     */
    public static function started(): bool
    {
        return self::$clientUntil !== null;
    }

    private static function requestStart(): float
    {
        $time = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        if (is_float($time) === true || is_int($time) === true) {
            return (float) $time;
        }
        return microtime(true);
    }
}
