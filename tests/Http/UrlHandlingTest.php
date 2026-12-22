<?php

declare(strict_types=1);

namespace RSSBridge\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RSSBridge\Http\CurlHttpClient;

final class UrlHandlingTest extends TestCase
{
    /**
     * @param list<mixed> $args
     */
    private static function invokePrivate(string $method, array $args): mixed
    {
        $reflection = new \ReflectionMethod(CurlHttpClient::class, $method);
        return $reflection->invokeArgs(null, $args);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string|int>|null}>
     */
    public static function parseHttpUrlProvider(): array
    {
        return [
            'https basic' => ['https://example.com/path?q=1', [
                'host' => 'example.com', 'port' => 443, 'scheme' => 'https', 'path' => '/path', 'query' => 'q=1',
            ]],
            'http default port and path' => ['http://example.com', [
                'host' => 'example.com', 'port' => 80, 'scheme' => 'http', 'path' => '/', 'query' => '',
            ]],
            'ipv6 literal with port' => ['https://[2001:db8::1]:8443/x', [
                'host' => '2001:db8::1', 'port' => 8443, 'scheme' => 'https', 'path' => '/x', 'query' => '',
            ]],
            'ipv6 loopback' => ['https://[::1]/', [
                'host' => '::1', 'port' => 443, 'scheme' => 'https', 'path' => '/', 'query' => '',
            ]],
            'trailing dot stripped' => ['http://example.com./', [
                'host' => 'example.com', 'port' => 80, 'scheme' => 'http', 'path' => '/', 'query' => '',
            ]],
            'explicit port and query' => ['https://example.com:8080/p?a=b&c=d', [
                'host' => 'example.com', 'port' => 8080, 'scheme' => 'https', 'path' => '/p', 'query' => 'a=b&c=d',
            ]],
            'unsupported scheme' => ['ftp://example.com/', null],
            'empty string' => ['', null],
            'not a url' => ['not a url', null],
        ];
    }

    /**
     * @param array<string, string|int>|null $expected
     */
    #[DataProvider('parseHttpUrlProvider')]
    public function testParseHttpUrl(string $url, ?array $expected): void
    {
        $result = self::invokePrivate('parseHttpUrl', [$url]);
        if ($expected === null) {
            $this->assertNull($result);
        } else {
            $this->assertSame($expected, $result);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: int, 3: string, 4: string}>
     */
    public static function buildUrlProvider(): array
    {
        return [
            'https default port omitted' => ['https', 'example.com', 443, '/x', 'https://example.com/x'],
            'https custom port' => ['https', 'example.com', 8443, '/x', 'https://example.com:8443/x'],
            'http default port omitted' => ['http', 'example.com', 80, '/', 'http://example.com/'],
            'ipv6 bracketed default port' => ['https', '2001:db8::1', 443, '/x', 'https://[2001:db8::1]/x'],
            'ipv6 bracketed custom port' => ['http', '::1', 8080, '/', 'http://[::1]:8080/'],
            'already bracketed no double' => ['https', '[2001:db8::1]', 443, '/x', 'https://[2001:db8::1]/x'],
        ];
    }

    #[DataProvider('buildUrlProvider')]
    public function testBuildUrl(string $scheme, string $host, int $port, string $path, string $expected): void
    {
        $this->assertSame($expected, self::invokePrivate('buildUrl', [$scheme, $host, $port, $path]));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function resolveReferenceProvider(): array
    {
        return [
            'absolute path' => ['https://example.com/dir/page', '/abs', 'https://example.com/abs'],
            'relative path' => ['https://example.com/dir/page', 'rel', 'https://example.com/dir/rel'],
            'parent segment' => ['https://example.com/dir/page', '../up', 'https://example.com/up'],
            'current segment' => ['https://example.com/dir/page', './same', 'https://example.com/dir/same'],
            'query only' => ['https://example.com/dir/page', '?q=2', 'https://example.com/dir/page?q=2'],
            'fragment preserves query' => ['https://example.com/p?q=1', '#f', 'https://example.com/p?q=1#f'],
            'protocol relative host' => ['https://example.com/dir/page', '//other.test/x', 'https://other.test/x'],
            'protocol relative ipv6' => ['https://example.com/dir/page', '//[2001:db8::2]:8443/x', 'https://[2001:db8::2]:8443/x'],
            'ipv6 base absolute path' => ['https://[2001:db8::1]/dir/page', '/x', 'https://[2001:db8::1]/x'],
            'ipv6 base relative' => ['https://[2001:db8::1]/dir/page', 'rel', 'https://[2001:db8::1]/dir/rel'],
            'directory base' => ['https://example.com/dir/', 'rel', 'https://example.com/dir/rel'],
        ];
    }

    #[DataProvider('resolveReferenceProvider')]
    public function testResolveReference(string $baseUrl, string $reference, string $expected): void
    {
        $base = self::invokePrivate('parseHttpUrl', [$baseUrl]);
        $this->assertIsArray($base);
        $this->assertSame($expected, self::invokePrivate('resolveReference', [$base, $reference]));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function removeDotSegmentsProvider(): array
    {
        return [
            'parent in middle' => ['/a/b/../c', '/a/c'],
            'current in middle' => ['/a/./b', '/a/b'],
            'leading parent' => ['/../a', '/a'],
            'trailing parent keeps slash' => ['/a/b/..', '/a/'],
            'trailing current keeps slash' => ['/a/b/.', '/a/b/'],
            'trailing slash kept' => ['/a/b/', '/a/b/'],
            'query suffix kept' => ['/a/../b?q=1', '/b?q=1'],
        ];
    }

    #[DataProvider('removeDotSegmentsProvider')]
    public function testRemoveDotSegments(string $path, string $expected): void
    {
        $this->assertSame($expected, self::invokePrivate('removeDotSegments', [$path]));
    }

    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function registrableDomainProvider(): array
    {
        return [
            'www' => ['www.example.com', 'example.com'],
            'apex' => ['example.com', 'example.com'],
            'deep subdomain' => ['a.b.example.com', 'example.com'],
            'ccTLD registry' => ['www.example.co.uk', 'example.co.uk'],
            'ipv4' => ['8.8.8.8', null],
            'ipv6' => ['2001:db8::1', null],
            'single label' => ['localhost', null],
        ];
    }

    #[DataProvider('registrableDomainProvider')]
    public function testRegistrableDomain(string $host, ?string $expected): void
    {
        $this->assertSame($expected, self::invokePrivate('registrableDomain', [$host]));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function sameEffectiveDomainProvider(): array
    {
        return [
            'sibling subdomains' => ['a.example.com', 'b.example.com', true],
            'identical' => ['example.com', 'example.com', true],
            'unrelated' => ['example.com', 'evil.com', false],
            'ccTLD siblings' => ['a.example.co.uk', 'b.example.co.uk', true],
            'apex and subdomain' => ['example.com', 'sub.example.com', true],
            'different ccTLD registry' => ['example.co.uk', 'example.com', false],
        ];
    }

    #[DataProvider('sameEffectiveDomainProvider')]
    public function testIsSameEffectiveDomain(string $a, string $b, bool $expected): void
    {
        $this->assertSame($expected, self::invokePrivate('isSameEffectiveDomain', [$a, $b]));
    }
}
