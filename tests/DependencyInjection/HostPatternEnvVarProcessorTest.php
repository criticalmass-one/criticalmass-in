<?php declare(strict_types=1);

namespace Tests\DependencyInjection;

use App\DependencyInjection\HostPatternEnvVarProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HostPatternEnvVarProcessorTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function lists(): iterable
    {
        yield 'mehrere Namen' => ['criticalmass.in, www.criticalmass.in', '^criticalmass\.in$,^www\.criticalmass\.in$'];
        yield 'leere Eintraege' => ['criticalmass.in,,', '^criticalmass\.in$'];
        yield 'leer' => ['', ''];
    }

    #[DataProvider('lists')]
    public function testHostNamesBecomeAnchoredPatterns(string $value, string $expected): void
    {
        self::assertSame($expected, (new HostPatternEnvVarProcessor())->getEnv('host_patterns', 'TRUSTED_HOSTS', static fn (): string => $value));
    }
}
