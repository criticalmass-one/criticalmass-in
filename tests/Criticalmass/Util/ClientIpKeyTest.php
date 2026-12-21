<?php declare(strict_types=1);

namespace Tests\Criticalmass\Util;

use App\Criticalmass\Util\ClientIpKey;
use PHPUnit\Framework\TestCase;

/**
 * F12: IP-Drosseln zaehlen IPv6 je /64, IPv4 je Adresse.
 */
final class ClientIpKeyTest extends TestCase
{
    public function testIpv4StaysTheFullAddress(): void
    {
        self::assertSame('203.0.113.7', ClientIpKey::fromIp('203.0.113.7'));
        self::assertNotSame(ClientIpKey::fromIp('203.0.113.7'), ClientIpKey::fromIp('203.0.113.8'));
    }

    public function testIpv6IsReducedToItsSlash64(): void
    {
        self::assertSame('2001:db8:1:2::/64', ClientIpKey::fromIp('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
        self::assertSame(ClientIpKey::fromIp('2001:db8:1:2::1'), ClientIpKey::fromIp('2001:db8:1:2:ffff:ffff:ffff:ffff'));
        self::assertNotSame(ClientIpKey::fromIp('2001:db8:1:2::1'), ClientIpKey::fromIp('2001:db8:1:3::1'));
    }

    public function testMissingOrInvalidAddressHasAFixedKey(): void
    {
        self::assertSame('unknown', ClientIpKey::fromIp(null));
        self::assertSame('unknown', ClientIpKey::fromIp('kein-ip'));
    }
}
