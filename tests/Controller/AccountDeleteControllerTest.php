<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Design\DesignChoice;
use App\Entity\User;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\BrowserKit\Cookie;
use Tests\Controller\V2\AbstractV2TestCase;

final class AccountDeleteControllerTest extends AbstractV2TestCase
{
    private const string EMAIL = 'konto-seite@example.org';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['cache.rate_limiter', 'cache.login_link', 'cache.remember_me'] as $pool) {
            self::getContainer()->get($pool)->clear();
        }
    }

    #[TestWith([DesignChoice::V1, '.btn-danger'])]
    #[TestWith([DesignChoice::V2, '.cm-btn-go'])]
    public function testTheAccountIsDeletedFromTheMemberArea(string $design, string $button): void
    {
        $this->useDesign($design);
        $this->consumeLoginLink($this->client, $this->link());

        $crawler = $this->client->request('GET', '/profile/');
        $crawler = $this->client->click($crawler->filter('#account-delete-link')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="account_delete"] ' . $button);
        self::assertSelectorTextContains('form[name="account_delete"] label', 'endgültig löschen');

        $this->client->submit($crawler->filter('form[name="account_delete"]')->form(['account_delete[confirmed]' => '1']));

        self::assertResponseRedirects('/');
        self::assertNull($this->account());

        $this->client->followRedirect();
        self::assertStringContainsString('Dein Konto ist gelöscht.', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/profile/');
        self::assertResponseRedirects();
    }

    public function testWithoutConfirmationOrTokenNothingHappens(): void
    {
        $this->consumeLoginLink($this->client, $this->link());

        $crawler = $this->client->request('GET', '/profile/delete');
        $this->client->submit($crawler->filter('form[name="account_delete"]')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Bitte bestätige', (string) $this->client->getResponse()->getContent());

        $this->client->request('POST', '/profile/delete', ['account_delete' => ['confirmed' => '1', '_token' => 'falsch']]);
        self::assertResponseStatusCodeSame(422);

        self::assertInstanceOf(User::class, $this->account());
    }

    public function testTheSameAddressStartsWithANewEmptyAccount(): void
    {
        // Ein zweites Geraet bleibt angemeldet.
        $this->consumeLoginLink($this->client, $this->link() . '&_remember_me=1');
        $oldCookie = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertInstanceOf(Cookie::class, $oldCookie);
        $this->client->getCookieJar()->clear();

        $this->consumeLoginLink($this->client, $this->link());
        $oldId = $this->account()?->getId();
        $crawler = $this->client->request('GET', '/profile/delete');
        $this->client->submit($crawler->filter('form[name="account_delete"]')->form(['account_delete[confirmed]' => '1']));
        self::assertNull($this->account());

        $this->client->getCookieJar()->clear();
        $this->consumeLoginLink($this->client, $this->link());

        $account = $this->account();
        self::assertInstanceOf(User::class, $account);
        self::assertNotSame($oldId, $account->getId());
        self::assertNull($account->getStravaId());
        self::assertNotNull($account->getSecurityStamp());

        // Das Cookie des geloeschten Kontos meldet nicht am neuen an.
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($oldCookie);
        $this->client->request('GET', '/profile/');
        self::assertResponseRedirects('/login');
    }

    private function link(): string
    {
        $handler = self::getContainer()->get('security.authenticator.login_link_handler.main');

        return $handler->createLoginLink($this->account() ?? User::forEmail(self::EMAIL), null, null, ['nonce' => bin2hex(random_bytes(8))])->getUrl();
    }

    private function account(): ?User
    {
        $this->em()->clear();

        return $this->em()->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
    }
}
