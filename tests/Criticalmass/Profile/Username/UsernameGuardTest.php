<?php declare(strict_types=1);

namespace Tests\Criticalmass\Profile\Username;

use App\Criticalmass\Profile\Username\UsernameGuard;
use App\Repository\UserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * F36: Schluessel, mit dem Benutzernamen verglichen werden.
 */
final class UsernameGuardTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sameKey(): iterable
    {
        yield 'Gross/klein' => ['MalteHuebner', 'maltehuebner'];
        yield 'Vollbreite (NFKC)' => ['ｍａｌｔｅｈｕｅｂｎｅｒ', 'maltehuebner'];
        yield 'Unsichtbares Zeichen' => ["malte\u{200B}huebner", 'maltehuebner'];
        yield 'Satzzeichen und Leerraum' => ['Malte_Huebner', 'malte huebner'];
        yield 'Diakritika' => ['Malte Hübner', 'malte hubner'];
        yield 'Ligatur' => ['ﬁx', 'fix'];
        yield 'Eszett' => ['Straße', 'STRASSE'];
    }

    #[DataProvider('sameKey')]
    public function testVariantsShareTheKey(string $a, string $b): void
    {
        self::assertSame(UsernameGuard::key($a), UsernameGuard::key($b));
    }

    public function testDifferentNamesKeepDifferentKeys(): void
    {
        self::assertNotSame(UsernameGuard::key('anna'), UsernameGuard::key('hanna'));
        self::assertNotSame('', UsernameGuard::key('🚲🚲'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function reserved(): iterable
    {
        yield 'admin' => ['Admin', true];
        yield 'Team-Name' => ['criticalmass.in Team', true];
        yield 'Domain' => ['Critical-Mass.in', true];
        yield 'Moderation' => ['Forum Moderation', true];
        yield 'gewoehnlicher Name' => ['Radlerin Kiel', false];
        yield 'admin im Wort' => ['Badminton-Fan', false];
        yield 'Stadtgruppe' => ['Critical Mass Kiel', false];
    }

    #[DataProvider('reserved')]
    public function testReservedNames(string $username, bool $expected): void
    {
        self::assertSame($expected, $this->guard()->isReserved($username));
    }

    public function testMixedScriptLookalikeIsConfusable(): void
    {
        if (!class_exists(\Spoofchecker::class)) {
            self::markTestSkipped('intl ohne Spoofchecker');
        }

        // Kyrillisches „а“ (U+0430) in einem lateinischen Namen.
        self::assertTrue($this->guard()->isConfusable("m\u{0430}ltehuebner"));
        self::assertFalse($this->guard()->isConfusable('maltehuebner'));
        self::assertFalse($this->guard()->isConfusable('Дмитрий'));
    }

    private function guard(): UsernameGuard
    {
        return new UsernameGuard($this->createStub(UserRepository::class));
    }
}
