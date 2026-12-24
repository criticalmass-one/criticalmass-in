<?php declare(strict_types=1);

namespace Tests\Criticalmass\Mail;

use App\Criticalmass\Mail\MailText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Exception\RfcComplianceException;

class MailTextTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function links(): iterable
    {
        yield 'mit Schema' => ['Bitte hier bestätigen: https://criticalmass-login.example/konto?x=1 danke'];
        yield 'nur www' => ['Bitte hier bestätigen: www.criticalmass-login.example danke'];
        yield 'nackte Domain mit Pfad' => ['Bitte hier bestätigen: criticalmass-login.example/konto danke'];
        yield 'Grossbuchstaben' => ['Bitte hier bestätigen: HTTPS://EVIL.EXAMPLE/LOGIN danke'];
    }

    #[DataProvider('links')]
    public function testLinksAreRemoved(string $text): void
    {
        $excerpt = MailText::excerpt($text, 300);

        self::assertStringNotContainsStringIgnoringCase('example', $excerpt);
        self::assertStringContainsString(MailText::LINK_PLACEHOLDER, $excerpt);
        self::assertStringStartsWith('Bitte hier bestätigen:', $excerpt);
    }

    public function testOrdinaryTextStaysReadable(): void
    {
        self::assertSame(
            'Treffpunkt ist z.B. um 19:30 Uhr am Rathaus, ca. 3.5 km.',
            MailText::excerpt("Treffpunkt ist z.B. um 19:30 Uhr\nam Rathaus, ca. 3.5 km.", 300)
        );
    }

    public function testHtmlAndControlCharactersAreStripped(): void
    {
        $excerpt = MailText::excerpt("<b>Wichtig</b>\r\nBcc: opfer@example.org\u{202E}", 300);

        self::assertStringNotContainsString('<b>', $excerpt);
        self::assertStringNotContainsString("\n", $excerpt);
        self::assertStringNotContainsString("\r", $excerpt);
        self::assertStringNotContainsString("\u{202E}", $excerpt);
    }

    public function testTheExcerptIsShortened(): void
    {
        $excerpt = MailText::excerpt(str_repeat('Kette rechts ', 100), 50);

        self::assertLessThanOrEqual(50, mb_strlen($excerpt));
        self::assertStringEndsWith('…', $excerpt);
    }

    public function testTheRecipientMustBeASingleAddress(): void
    {
        self::assertSame('leser@example.org', MailText::recipient(' leser@example.org ')->getAddress());

        $this->expectException(RfcComplianceException::class);

        // Address::create() machte daraus eine Mail an angreifer@example.com (F21).
        MailText::recipient('kontakt@adfc.example <angreifer@example.com>');
    }
}
