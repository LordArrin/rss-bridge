<?php

declare(strict_types=1);

namespace RSSBridge\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RSSBridge\Http\IpResolver;

final class IpResolverTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('HTTP_NAT64_PREFIX');
        $this->resetNat64Cache();
    }

    protected function tearDown(): void
    {
        putenv('HTTP_NAT64_PREFIX');
        $this->resetNat64Cache();
    }

    /**
     * The NAT64 prefix is cached in private statics once per process; reset it
     * so each test can install its own HTTP_NAT64_PREFIX.
     */
    private function resetNat64Cache(): void
    {
        $loaded = new \ReflectionProperty(IpResolver::class, 'nat64PrefixLoaded');
        $loaded->setValue(null, false);
        $prefix = new \ReflectionProperty(IpResolver::class, 'nat64Prefix');
        $prefix->setValue(null, null);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function matchesProvider(): array
    {
        return [
            'v4 in range'            => ['8.8.8.8', '8.8.8.8/32', true],
            'v4 out of range'        => ['8.8.8.8', '10.0.0.0/8', false],
            'v4 private'             => ['192.168.1.1', '192.168.0.0/16', true],
            'v6 loopback native'     => ['::1', '::1/128', true],
            'v6 unspecified native'  => ['::', '::/128', true],
            'v6 ula'                 => ['fd00::1', 'fc00::/7', true],
            'v6 link-local'          => ['fe80::1', 'fe80::/10', true],
            'v6 public not ula'      => ['2606:4700:4700::1111', 'fc00::/7', false],
            'mapped v4 loopback'     => ['::ffff:127.0.0.1', '127.0.0.0/8', true],
            'mapped v4 public'       => ['::ffff:8.8.8.8', '127.0.0.0/8', false],
            'nat64 wkp loopback'     => ['64:ff9b::7f00:1', '127.0.0.0/8', true],
            'nat64 wkp public'       => ['64:ff9b::808:808', '127.0.0.0/8', false],
            '6to4 loopback'          => ['2002:7f00:1::', '127.0.0.0/8', true],
            '6to4 public'            => ['2002:808:808::', '127.0.0.0/8', false],
            'v4 vs v6 cidr'          => ['8.8.8.8', 'fc00::/7', false],
            'v6 vs v4 cidr'          => ['2606:4700:4700::1111', '127.0.0.0/8', false],
        ];
    }

    #[DataProvider('matchesProvider')]
    public function testMatches(string $ip, string $cidr, bool $expected): void
    {
        $this->assertSame($expected, IpResolver::matches($ip, $cidr));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
     */
    public static function nat64Provider(): array
    {
        $specs = [
            '2001:db8::/32',
            '2001:db8:0:ff::/40',
            '2001:db8:64::/48',
            '2001:db8:64:ff::/56',
            '2001:db8:64:ff::/64',
            '2001:db8:64::/96',
        ];
        $cases = [];
        foreach ($specs as $spec) {
            $cases[$spec . ' loopback'] = [$spec, '127.0.0.1', '127.0.0.0/8', true];
            $cases[$spec . ' public'] = [$spec, '8.8.8.8', '127.0.0.0/8', false];
        }
        return $cases;
    }

    #[DataProvider('nat64Provider')]
    public function testNat64Nsp(string $prefix, string $v4, string $cidr, bool $expected): void
    {
        putenv('HTTP_NAT64_PREFIX=' . $prefix);
        $this->resetNat64Cache();

        [$base, $len] = explode('/', $prefix);
        $address = self::buildNat64($base, (int) $len, $v4);

        $this->assertSame($expected, IpResolver::matches($address, $cidr));
    }

    public function testNspInactiveWithoutEnv(): void
    {
        $this->assertFalse(IpResolver::matches('2001:db8:64::7f00:1', '127.0.0.0/8'));
        $this->assertTrue(IpResolver::matches('64:ff9b::7f00:1', '127.0.0.0/8'));
    }

    public function testInvalidNspPrefixIgnored(): void
    {
        putenv('HTTP_NAT64_PREFIX=2001:db8::/64');
        $this->resetNat64Cache();
        // /64 is a valid RFC 6052 length; the embedded loopback must unwrap.
        $address = self::buildNat64('2001:db8::', 64, '127.0.0.1');
        $this->assertTrue(IpResolver::matches($address, '127.0.0.0/8'));

        putenv('HTTP_NAT64_PREFIX=2001:db8::/50');
        $this->resetNat64Cache();
        // /50 is not an RFC 6052 length -> ignored, no unwrap.
        $this->assertFalse(IpResolver::matches('2001:db8:0:0:0:7f00:1:0', '127.0.0.0/8'));
    }

    public function testDefaultBlocklist(): void
    {
        $resolver = new IpResolver();
        $this->assertTrue($resolver->isBlocked('127.0.0.1'));
        $this->assertTrue($resolver->isBlocked('10.0.0.1'));
        $this->assertTrue($resolver->isBlocked('::1'));
        $this->assertTrue($resolver->isBlocked('fd00::1'));
        $this->assertFalse($resolver->isBlocked('8.8.8.8'));
        $this->assertFalse($resolver->isBlocked('2606:4700:4700::1111'));
    }

    public function testWhitelistOverridesBlocklist(): void
    {
        // The original bug: ::1 could never be whitelisted because the address
        // was unconditionally unwrapped to 4 bytes before the v6 CIDR compare.
        $v6 = new IpResolver(null, '::1');
        $this->assertFalse($v6->isBlocked('::1'));
        $this->assertTrue($v6->isBlocked('::2'));

        $v4 = new IpResolver(null, '127.0.0.1');
        $this->assertFalse($v4->isBlocked('127.0.0.1'));
        $this->assertTrue($v4->isBlocked('127.0.0.2'));
    }

    private static function buildNat64(string $base, int $len, string $v4): string
    {
        $offsets = match ($len) {
            32 => [4, 5, 6, 7],
            40 => [5, 6, 7, 9],
            48 => [6, 7, 9, 10],
            56 => [7, 9, 10, 11],
            64 => [9, 10, 11, 12],
            default => [12, 13, 14, 15],
        };

        $bin = inet_pton($base);
        $v4bin = inet_pton($v4);
        if ($bin === false || $v4bin === false) {
            throw new \InvalidArgumentException('Invalid IP address in NAT64 test fixture');
        }

        foreach ($offsets as $i => $byte) {
            $bin[$byte] = $v4bin[$i];
        }

        $result = inet_ntop($bin);
        if ($result === false) {
            throw new \InvalidArgumentException('inet_ntop() failed on the constructed address');
        }

        return $result;
    }
}
