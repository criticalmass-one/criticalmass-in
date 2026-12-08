<?php declare(strict_types=1);

namespace Tests\Controller;

class ProfilePhotoControllerTest extends AbstractControllerTestCase
{
    public function testUploadPageRendersForUserWithoutProfilePhoto(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $this->assertNull($this->getUser('testuser@criticalmass.in')->getImageName());

        // Nur dev prueft die Routen-Anforderungen streng. Dort scheiterte die Seite mit
        // einem 500er, weil der leere Bildpfad nicht auf "path: .+" von
        // liip_imagine_filter passt; in test und prod entstand ein kaputtes <img>.
        $client->getContainer()->get('router')->getGenerator()->setStrictRequirements(true);

        $crawler = $client->request('GET', '/profile/profilephoto');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
        $this->assertCount(0, $crawler->filter('img.img-thumbnail'));
        $this->assertCount(1, $crawler->filter('.fa-user.fa-3x'));
        $this->assertCount(1, $crawler->filter('input[type="file"]'));
    }

    public function testUploadPageRedirectsWithoutLogin(): void
    {
        $client = static::createClient();

        $client->request('GET', '/profile/profilephoto');

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }
}
