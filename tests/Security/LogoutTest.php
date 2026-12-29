<?php declare(strict_types=1);

namespace Tests\Security;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Tests\Controller\AbstractControllerTestCase;

/**
 * Fund F38: Abmelden nur per POST-Formular mit CSRF-Token aus dem Menue.
 */
final class LogoutTest extends AbstractControllerTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->loginAs($this->client, 'testuser@criticalmass.in');
    }

    public function testAForeignLinkDoesNotSignOut(): void
    {
        $this->client->request('GET', '/logout', [], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertTrue($this->isSignedIn());
    }

    public function testALinkToLogoutShowsTheButton(): void
    {
        $crawler = $this->client->request('GET', '/logout');

        self::assertResponseIsSuccessful();
        self::assertTrue($this->isSignedIn());

        $crawler = $this->client->request('GET', '/logout');
        $this->client->submit($crawler->filter('.login-card')->selectButton('Abmelden')->form(), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertFalse($this->isSignedIn());
    }

    public function testPostWithoutTokenDoesNotSignOut(): void
    {
        $this->client->request('POST', '/logout', [], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertTrue($this->isSignedIn());
    }

    public function testAForeignFormWithTheTokenDoesNotSignOut(): void
    {
        $form = $this->logoutForm();

        $this->client->submit($form, [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertTrue($this->isSignedIn());
    }

    public function testTheMenuSignsOut(): void
    {
        $form = $this->logoutForm();
        self::assertSame('POST', $form->getMethod());

        $this->client->submit($form, [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        self::assertResponseRedirects();
        self::assertFalse($this->isSignedIn());
    }

    public function testTheMenuHasNoLogoutLink(): void
    {
        $crawler = $this->client->request('GET', '/profile/');

        self::assertCount(0, $crawler->filter('a[href$="/logout"]'));
    }

    private function logoutForm(): \Symfony\Component\DomCrawler\Form
    {
        $crawler = $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();

        return $crawler->selectButton('Abmelden')->form();
    }

    private function isSignedIn(): bool
    {
        $this->client->request('GET', '/profile/');

        return $this->client->getResponse()->isSuccessful();
    }
}
