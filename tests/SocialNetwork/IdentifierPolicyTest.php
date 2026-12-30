<?php declare(strict_types=1);

namespace Tests\SocialNetwork;

use App\Criticalmass\SocialNetwork\IdentifierPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IdentifierPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function acceptedProvider(): iterable
    {
        yield 'Twitter' => ['https://twitter.com/criticalmassHH', 'twitter'];
        yield 'Facebook profile.php' => ['https://www.facebook.com/profile.php?id=100064123456789', 'facebook_profile'];
        yield 'Instagram mit Query' => ['https://www.instagram.com/criticalmass/?hl=de', 'instagram_profile'];
        yield 'Schrägstrich am Ende' => ['https://www.instagram.com/criticalmass/', 'instagram_profile'];
        yield 'Umlautdomain' => ['https://münster.de/', 'homepage'];
        yield 'Punycode' => ['https://xn--mnster-3ya.de/', 'homepage'];
        yield 'Port' => ['https://example.de:8443/termine', 'homepage'];
        yield 'http' => ['http://example.de', 'homepage'];
        yield 'Mastodon-Handle' => ['@criticalmass@mastodon.social', 'mastodon'];
        yield 'Mastodon-Handle ohne @' => ['criticalmass@mastodon.social', 'mastodon'];
        yield 'Mastodon-Adresse' => ['https://mastodon.social/@criticalmass', 'mastodon'];
        yield 'Bluesky-Handle' => ['criticalmass.bsky.social', 'bluesky_profile'];
        yield 'Bluesky eigene Domain' => ['criticalmass.de', 'bluesky_profile'];
        yield 'Bluesky-Adresse' => ['https://bsky.app/profile/criticalmass.bsky.social', 'bluesky_profile'];
        yield 'Unterstrich im Namen' => ['https://critical_mass.example.org/', 'homepage'];
        yield 'Name mit Ziffern' => ['https://1000raeder.de/', 'homepage'];
        yield 'Endung im Namen' => ['https://mein-local.de/', 'homepage'];
    }

    #[DataProvider('acceptedProvider')]
    public function testAccepted(string $identifier, ?string $network): void
    {
        self::assertTrue(IdentifierPolicy::isAcceptable($identifier, $network));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function rejectedProvider(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1/admin', 'homepage'];
        yield 'verkürzte IPv4' => ['http://127.1/', 'homepage'];
        yield 'hexadezimale IPv4' => ['http://0x7f.1/', 'homepage'];
        yield 'IPv6' => ['http://[::1]/', 'homepage'];
        yield 'Metadaten' => ['http://169.254.169.254/latest/meta-data/', 'homepage'];
        yield 'localhost' => ['http://localhost:8080/', 'homepage'];
        yield 'sub.localhost' => ['http://foo.localhost/', 'homepage'];
        yield 'Name ohne Punkt' => ['http://intranet/', 'homepage'];
        yield 'Adresse im Namen: nip.io' => ['https://127.0.0.1.nip.io/', 'homepage'];
        yield 'Adresse im Namen: sslip.io' => ['https://10-0-0-1.sslip.io/', 'homepage'];
        yield 'localtest.me' => ['https://foo.localtest.me/', 'homepage'];
        yield '.internal' => ['http://metadata.google.internal/', 'homepage'];
        yield '.local' => ['http://drucker.local/', 'homepage'];
        yield '.lan mit Punkt am Ende' => ['http://nas.lan./', 'homepage'];
        yield '.home.arpa' => ['http://nas.home.arpa/', 'homepage'];
        yield 'fritz.box' => ['http://fritz.box/', 'homepage'];
        yield 'Sonderziffern' => ['http://①②⑦.0.0.1/', 'homepage'];
        yield 'kodierter Punkt im Host' => ['http://127.0.0%2e1/', 'homepage'];
        yield 'kodierte Endung im Host' => ['https://nas.example%2elocal/', 'homepage'];
        yield 'zu lang' => ['https://example.org/' . str_repeat('a', 240), 'homepage'];
        yield 'Mastodon-Handle auf interne Endung' => ['@a@chat.internal', 'mastodon'];
        yield 'javascript' => ['javascript:alert(1)', 'homepage'];
        yield 'file' => ['file:///etc/passwd', 'homepage'];
        yield 'nur Handle' => ['@criticalmass', 'twitter'];
        yield 'Leerzeichen' => ['https://twitter.com/a b', 'twitter'];
        yield 'Mastodon-Handle auf IP' => ['@a@127.0.0.1', 'mastodon'];
        yield 'Mastodon-Handle auf localhost' => ['@a@localhost', 'mastodon'];
        yield 'blosse Domain ohne Bluesky' => ['criticalmass.de', 'homepage'];
        yield 'Bluesky-Handle auf IP' => ['127.0.0.1', 'bluesky_profile'];
        yield 'Bluesky-Handle localhost' => ['a.localhost', 'bluesky_profile'];
    }

    #[DataProvider('rejectedProvider')]
    public function testRejected(string $identifier, ?string $network): void
    {
        self::assertFalse(IdentifierPolicy::isAcceptable($identifier, $network));
    }

    public function testNormalizeCompletesTheScheme(): void
    {
        self::assertSame('https://instagram.com/criticalmass', IdentifierPolicy::normalize(' instagram.com/criticalmass ', 'instagram_profile'));
        self::assertSame('criticalmass.bsky.social', IdentifierPolicy::normalize('criticalmass.bsky.social', 'bluesky_profile'));
        self::assertSame('@criticalmass', IdentifierPolicy::normalize('@criticalmass', 'twitter'));
    }
}
