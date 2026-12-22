<?php

declare(strict_types=1);

namespace RSSBridge\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RSSBridge\Http\CurlHttpClient;

final class CurlHttpClientTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('HTTP_IP_RESOLVE');
    }

    /**
     * Keys '4' and '6' are numeric strings and become int keys, so the outer
     * array is array<int|string, ...>, not array<string, ...>.
     *
     * @return array<int|string, array{0: string, 1: int|null}>
     */
    public static function ipResolveProvider(): array
    {
        return [
            'auto'    => ['auto', null],
            'v4'      => ['v4', CURL_IPRESOLVE_V4],
            'ipv4'    => ['ipv4', CURL_IPRESOLVE_V4],
            '4'       => ['4', CURL_IPRESOLVE_V4],
            'v6'      => ['v6', CURL_IPRESOLVE_V6],
            'ipv6'    => ['ipv6', CURL_IPRESOLVE_V6],
            '6'       => ['6', CURL_IPRESOLVE_V6],
            'garbage' => ['garbage', null],
            'empty'   => ['', null],
        ];
    }

    #[DataProvider('ipResolveProvider')]
    public function testIpResolveMapping(string $env, ?int $expected): void
    {
        putenv('HTTP_IP_RESOLVE=' . $env);
        $method = new \ReflectionMethod(CurlHttpClient::class, 'ipResolveFromEnvironment');
        $this->assertSame($expected, $method->invoke(null));
    }

    public function testSsrfBlocksPrivateLiteral(): void
    {
        $this->expectException(\HttpException::class);
        CurlHttpClient::ssrfResolveEntries('http://127.0.0.1/');
    }

    public function testSsrfBlocksV6LoopbackLiteral(): void
    {
        $this->expectException(\HttpException::class);
        CurlHttpClient::ssrfResolveEntries('http://[::1]/');
    }

    public function testSsrfAllowsPublicLiteral(): void
    {
        $this->assertSame([], CurlHttpClient::ssrfResolveEntries('http://93.184.216.34/'));
    }

    public function testSsrfViaProxyBlocksInternalTld(): void
    {
        $this->expectException(\HttpException::class);
        CurlHttpClient::ssrfResolveEntries('http://printer.local/', true);
    }

    public function testSsrfViaProxyAllowsPublicName(): void
    {
        // viaProxy performs only literal/TLD checks, no DNS resolution.
        $this->assertSame([], CurlHttpClient::ssrfResolveEntries('https://example.com/', true));
    }
}
