<?php declare(strict_types=1);

namespace Tests\Criticalmass\Mail;

use App\Criticalmass\Mail\EmailNormalizer;
use PHPUnit\Framework\TestCase;

class EmailNormalizerTest extends TestCase
{
    public function testAddressesAreTrimmedAndLowercased(): void
    {
        self::assertSame('radler@example.org', EmailNormalizer::normalize("  Radler@Example.ORG \n"));
    }

    public function testTheNormalizedAddressKeepsItsTag(): void
    {
        // Zum Versenden bleibt die Adresse, wie sie ist -- nur kleiner.
        self::assertSame('radler+cm@example.org', EmailNormalizer::normalize('Radler+CM@example.org'));
    }

    public function testAllSpellingsOfAMailboxShareOneLimiterKey(): void
    {
        $key = EmailNormalizer::limiterKey('radler@example.org');

        self::assertSame($key, EmailNormalizer::limiterKey('RADLER@example.org'));
        self::assertSame($key, EmailNormalizer::limiterKey(' radler+eins@Example.org'));
        self::assertSame($key, EmailNormalizer::limiterKey('radler+zwei@example.org'));
        self::assertNotSame($key, EmailNormalizer::limiterKey('andere@example.org'));
    }

    public function testGmailIgnoresDotsAndTheGooglemailDomain(): void
    {
        $key = EmailNormalizer::limiterKey('victim@gmail.com');

        self::assertSame($key, EmailNormalizer::limiterKey('v.ictim@gmail.com'));
        self::assertSame($key, EmailNormalizer::limiterKey('V.i.C.t.I.m+x@GoogleMail.com'));
        self::assertSame($key, EmailNormalizer::limiterKey('vi.ctim@googlemail.com'));

        // Andere Anbieter unterscheiden Punkte; dort bleiben sie stehen.
        self::assertNotSame(
            EmailNormalizer::limiterKey('victim@example.org'),
            EmailNormalizer::limiterKey('v.ictim@example.org'),
        );
    }
}
