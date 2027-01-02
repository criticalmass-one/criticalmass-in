<?php declare(strict_types=1);

namespace Tests\Criticalmass\RateLimit;

use App\Criticalmass\RateLimit\ClientNetwork;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Fund G18: Mit einem eigenen /64 hatte jede IPv6-Anfrage einen frischen Eimer.
 */
final class ClientNetworkTest extends TestCase
{
    public function testIpv4AddressesStandAlone(): void
    {
        self::assertSame('203.0.113.7', ClientNetwork::fromIp('203.0.113.7'));
        self::assertNotSame(ClientNetwork::fromIp('203.0.113.7'), ClientNetwork::fromIp('203.0.113.8'));
    }

    public function testIpv6AddressesOfOneNetworkShareAKey(): void
    {
        $first = ClientNetwork::fromIp('2001:db8:1234:5678::1');
        $second = ClientNetwork::fromIp('2001:db8:1234:5678:ffff:eeee:dddd:cccc');

        self::assertSame('2001:db8:1234:5678::/64', $first);
        self::assertSame($first, $second);
        self::assertNotSame($first, ClientNetwork::fromIp('2001:db8:1234:5679::1'));
    }

    public function testMappedIpv4IsTreatedAsIpv4(): void
    {
        self::assertSame('192.0.2.1', ClientNetwork::fromIp('::ffff:192.0.2.1'));
    }

    public function testMissingAddressGivesAnEmptyKey(): void
    {
        self::assertSame('', ClientNetwork::fromIp(null));
    }

    public function testRequestUsesTheClientIp(): void
    {
        $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => '2a02:8108:1:2:3:4:5:6']);

        self::assertSame('2a02:8108:1:2::/64', ClientNetwork::of($request));
    }

    /**
     * Kein Ratenbegrenzer im Code darf die rohe Client-IP als Schluessel nehmen.
     */
    public function testNoLimiterIsKeyedByTheRawClientIp(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 3) . '/src'));

        foreach ($files as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            self::assertDoesNotMatchRegularExpression(
                '/(Limiter|limiter)[^;\n]*->create\([^;\n]*getClientIp\(\)/',
                $source,
                sprintf('%s schluesselt einen Ratenbegrenzer mit getClientIp(); ClientNetwork::of() nehmen.', $file->getPathname()),
            );
        }
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function wideNetworks(): iterable
    {
        yield 'IPv6 je /48' => ['2a02:8108:1:2:3:4:5:6', '2a02:8108:1::/48'];
        yield 'anderes /64, dasselbe /48' => ['2a02:8108:1:ffff::1', '2a02:8108:1::/48'];
        yield 'IPv4 je /24' => ['192.0.2.77', '192.0.2.0/24'];
        yield 'IPv4 in IPv6' => ['::ffff:192.0.2.1', '192.0.2.0/24'];
        yield 'ohne Adresse' => [null, ''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('wideNetworks')]
    public function testWideNetworkCoversWhatAProviderHandsOutAtOnce(?string $ip, string $expected): void
    {
        self::assertSame($expected, ClientNetwork::wideFromIp($ip));
    }
}
