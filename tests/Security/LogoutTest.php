<?php declare(strict_types=1);

namespace Tests\Security;

use App\Design\DesignChoice;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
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

    /** Mit dem Abmelden enden die Entwuerfe des Routeneditors (assets/lib/route_draft.js). */
    #[TestWith(['v1'])]
    #[TestWith(['v2'])]
    public function testEveryLogoutFormForgetsTheDrafts(string $design): void
    {
        $_ENV['FEATURE_DESIGN_V2'] = 'true';
        $this->client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, $design));

        try {
            foreach (['/profile/', '/logout'] as $path) {
                $forms = $this->client->request('GET', $path)->filter('form[action$="/logout"]');
                self::assertGreaterThan(0, $forms->count(), $path);
                self::assertCount($forms->count(), $forms->filter('[data-controller="forget-drafts"][data-action="submit->forget-drafts#forget"]'), $path);
            }
        } finally {
            unset($_ENV['FEATURE_DESIGN_V2']);
        }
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
