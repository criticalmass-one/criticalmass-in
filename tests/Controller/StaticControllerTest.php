<?php declare(strict_types=1);

namespace Tests\Controller;

class StaticControllerTest extends AbstractControllerTestCase
{
    public function testPrivacyPolicyNamesControllerHosterAndRights(): void
    {
        $client = static::createClient();

        $client->request('GET', '/content/privacy');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h2', 'Datenschutzerklärung');

        $text = (string) $client->getResponse()->getContent();

        foreach (['Stand: Dezember 2026', 'manitu GmbH', 'Passkey', 'Strava', 'maps.jetzt', 'Art. 21 DSGVO', 'Landesbeauftragte für den Datenschutz Niedersachsen'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }

        // Reste des alten Mustertextes und der zweiten Seite.
        foreach (['Privacy Shield', 'Newsletter abonnieren', 'bcrypt', 'tiles.caldera.cc', 'Wikimedia'] as $outdated) {
            $this->assertStringNotContainsString($outdated, $text);
        }
    }

    public function testFormerSecondPrivacyPageRedirectsToThePrivacyPolicy(): void
    {
        $client = static::createClient();

        $client->request('GET', '/content/gdpr');

        $this->assertResponseRedirects('/content/privacy', 301);
    }

    public function testImprintNamesTheCurrentLaw(): void
    {
        $client = static::createClient();

        $client->request('GET', '/content/impress');

        $this->assertResponseIsSuccessful();

        $text = (string) $client->getResponse()->getContent();

        $this->assertStringContainsString('§ 5 DDG', $text);
        $this->assertStringContainsString('§ 18 Abs. 2 MStV', $text);
        $this->assertStringNotContainsString('§ 5 TMG', $text);
    }

    public function testUnknownSlugIsNotFound(): void
    {
        $client = static::createClient();

        $client->request('GET', '/content/gibt-es-nicht');

        $this->assertResponseStatusCodeSame(404);
    }
}
