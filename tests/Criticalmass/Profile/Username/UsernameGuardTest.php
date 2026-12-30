<?php declare(strict_types=1);

namespace Tests\Criticalmass\Profile\Username;

use App\Criticalmass\Profile\Username\UsernameGuard;
use App\Repository\UserRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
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

    /**
     * Unsichtbare Fuellzeichen, die keine Format-Zeichen sind (\p{Lo}, \p{So}).
     *
     * @return iterable<string, array{string}>
     */
    public static function invisibleFillers(): iterable
    {
        yield 'Hangul Filler U+3164' => ["Malte\u{3164}"];
        yield 'Hangul Jungseong Filler U+1160' => ["Mal\u{1160}te"];
        yield 'Hangul Choseong Filler U+115F' => ["\u{115F}Malte"];
        yield 'Halfwidth Hangul Filler U+FFA0' => ["Malte\u{FFA0}"];
        yield 'Braille Blank U+2800' => ["Malte\u{2800}"];
        yield 'Variantenselektor' => ["Malte\u{FE0F}"];
        yield 'Mongolischer Selektor' => ["Ma\u{180B}lte"];
    }

    #[DataProvider('invisibleFillers')]
    public function testInvisibleFillersAreStripped(string $username): void
    {
        self::assertSame('malte', UsernameGuard::normalize($username));
        self::assertSame(UsernameGuard::key('Malte'), UsernameGuard::key($username));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sameSkeleton(): iterable
    {
        yield 'grosses I statt l' => ['MaItehuebner', 'maltehuebner'];
        yield 'Ziffer 1 statt l' => ['Ma1tehuebner', 'maltehuebner'];
        yield 'rn statt m' => ['rnaltehuebner', 'maltehuebner'];
        yield 'ue statt ü' => ['Malte Huebner', 'Malte Hübner'];
        yield 'ae statt ä' => ['Jaeger', 'Jäger'];
        yield 'oe statt ö' => ['Koeln', 'Köln'];
        yield 'Null statt O' => ['R0land', 'Roland'];
        yield 'vv statt w' => ['VVolfgang', 'Wolfgang'];
    }

    #[DataProvider('sameSkeleton')]
    public function testLookalikesShareTheSkeleton(string $a, string $b): void
    {
        self::assertSame(UsernameGuard::skeleton($a), UsernameGuard::skeleton($b));
    }

    public function testDifferentNamesKeepDifferentSkeletons(): void
    {
        self::assertNotSame(UsernameGuard::skeleton('anna'), UsernameGuard::skeleton('hanna'));
        self::assertNotSame(UsernameGuard::skeleton('Malte'), UsernameGuard::skeleton('Marta'));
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
        yield 'Stadtgruppe mit In…' => ['Critical Mass Innsbruck', false];
        yield 'rn statt m' => ['Adrnin', true];
        yield 'l statt i' => ['Admln', true];
        yield 'Null statt o' => ['m0derator', true];
        yield 'Null am Ende' => ['Moderat0r', true];
        yield 'Plattform mit Zusatz' => ['criticalmass-in-official', true];
        yield 'Plattform in CamelCase' => ['CriticalMassInOfficial', true];
        yield 'Rollenwort in CamelCase' => ['AdminTeam', true];
        yield 'Fuellzeichen im Rollenwort' => ["Ad\u{3164}min", true];
        yield 'kyrillische Grossbuchstaben' => ["\u{422}\u{415}\u{410}\u{41C}", true];
        yield 'armenisches o' => ["supp\u{0585}rt", true];
        yield 'kyrillischer Name' => ['Дмитрий', false];
        yield 'griechischer Name' => ['Ποδήλατο', false];
        yield 'Umlaute' => ['Jörg Müller', false];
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

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function existingNames(): iterable
    {
        yield 'kyrillische Grossbuchstaben' => ["\u{422}\u{41E}\u{41C}", 'TOM', true];
        yield 'kyrillisch, anderer Name klein' => ["\u{422}\u{41E}\u{41C}", 'Tom', true];
        yield 'griechische Grossbuchstaben' => ["\u{39A}\u{391}\u{3A4}\u{39F}", 'KATO', true];
        yield 'aehnlich, aber verschieden' => ['Tim', 'Tom', false];
        yield 'andere Schrift, andere Form' => ['Иван', 'Ivan', false];
    }

    #[DataProvider('existingNames')]
    public function testNamesAreComparedAsTheyAreShown(string $username, string $existing, bool $expected): void
    {
        $query = $this->createStub(Query::class);
        $query->method('getArrayResult')->willReturn([['id' => 1, 'username' => $existing]]);
        $builder = $this->createStub(QueryBuilder::class);
        $builder->method('select')->willReturnSelf();
        $builder->method('where')->willReturnSelf();
        $builder->method('getQuery')->willReturn($query);
        $repository = $this->createStub(UserRepository::class);
        $repository->method('createQueryBuilder')->willReturn($builder);

        self::assertSame($expected, (new UsernameGuard($repository))->isTaken($username));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function invisibleCharacters(): iterable
    {
        yield 'Schreibrichtung U+202E' => ["Rad\u{202E}nimda", true];
        yield 'Isolierung U+2067' => ["Rad\u{2067}nimda", true];
        yield 'Richtungsmarke U+200F' => ["Rad\u{200F}", true];
        yield 'Leerraum ohne Breite U+200B' => ["Mal\u{200B}te", true];
        yield 'Verbinder in lateinischer Schrift' => ["Mal\u{200D}te", true];
        yield 'Hangul-Fuellzeichen' => ["\u{3164}Malte", true];
        yield 'Leeres Braille-Feld' => ["\u{2800}", true];
        yield 'Selektor hinter einem Buchstaben' => ["Malte\u{FE0F}", true];
        yield 'Zeilentrenner' => ["Mal\u{2028}te", true];
        yield 'Steuerzeichen' => ["Mal\nte", true];
        yield 'kein UTF-8' => ["Mal\xFFte", true];
        yield 'Umlaute und Leerzeichen' => ['Malte Hübner', false];
        yield 'Emoji' => ["Rad \u{2764}\u{FE0F}", false];
        yield 'zusammengesetztes Emoji' => ["\u{1F469}\u{1F3FD}\u{200D}\u{1F692}", false];
        yield 'Emoji mit Selektor und Verbinder' => ["\u{1F3F3}\u{FE0F}\u{200D}\u{1F308}", false];
        yield 'Tastenziffer' => ["1\u{FE0F}\u{20E3}", false];
        yield 'Persisch' => ["\u{0645}\u{06CC}\u{200C}\u{0631}\u{0648}\u{0645}", false];
        yield 'Hebraeisch' => ['רוכב', false];
        yield 'Kyrillisch' => ['Велосипед', false];
    }

    #[DataProvider('invisibleCharacters')]
    public function testInvisibleAndDirectionalCharactersAreFound(string $username, bool $expected): void
    {
        self::assertSame($expected, UsernameGuard::hasInvisibleCharacters($username));
    }
}
