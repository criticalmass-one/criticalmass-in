<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\User;

class ProfileManagementControllerTest extends AbstractControllerTestCase
{
    public function testProfilePageAccessibleWhenLoggedIn(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $client->request('GET', '/profile/');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testProfilePageRedirectsWithoutLogin(): void
    {
        $client = static::createClient();

        $client->request('GET', '/profile/');

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testProfilePageContainsUsername(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $crawler = $client->request('GET', '/profile/');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('testuser', $crawler->text());
    }

    public function testEditUsernameAccessibleWhenLoggedIn(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $client->request('GET', '/profile/username');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testEmailAddressCannotBeChanged(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $crawler = $client->request('GET', '/profile/');
        $this->assertCount(0, $crawler->filter('a[href*="/profile/email"]'));

        $client->request('POST', '/profile/email', ['user_email' => ['email' => 'admin@criticalmass.in']]);

        $users = static::getContainer()->get('doctrine')->getRepository(User::class);
        $this->assertCount(1, $users->findBy(['email' => 'admin@criticalmass.in']));
        $this->assertNotNull($users->findOneBy(['email' => 'testuser@criticalmass.in']));
    }
}
