<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\User;
use App\Repository\WebauthnCredentialRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class OauthDisconnectControllerTest extends AbstractControllerTestCase
{
    private KernelBrowser $client;
    private ?int $userId = null;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    protected function tearDown(): void
    {
        if (null !== $this->userId) {
            $em = $this->em();
            $em->clear();
            $user = $em->find(User::class, $this->userId);

            if (null !== $user) {
                $em->remove($user);
                $em->flush();
            }
        }

        parent::tearDown();
    }

    public function testStravaAccountWithoutAddressSeesHintButCannotDisconnect(): void
    {
        $user = $this->createOauthUser(email: '', stravaId: '12345');
        $this->client->loginUser($user, 'user');

        $crawler = $this->client->request('GET', '/profile/');

        self::assertResponseIsSuccessful();
        $hint = $crawler->filter('#oauth-migration-hint');
        self::assertCount(1, $hint);
        self::assertStringContainsString('Strava', $hint->text());
        self::assertCount(1, $hint->selectLink('Passkey einrichten'));
        self::assertCount(1, $hint->selectLink('E-Mail-Adresse hinterlegen'));
        self::assertCount(0, $hint->filter('form'));

    }

    public function testServerRefusesDisconnectWithoutAnotherWayIn(): void
    {
        // Beim Laden der Seite hat das Konto einen Passkey, beim Absenden nicht mehr.
        $passkeys = [1, 0];
        $repository = $this->createStub(WebauthnCredentialRepository::class);
        $repository->method('countForUser')->willReturnCallback(static function () use (&$passkeys): int {
            return count($passkeys) > 1 ? array_shift($passkeys) : $passkeys[0];
        });

        $user = $this->createOauthUser(email: '', stravaId: '12345');
        $this->client->disableReboot();
        $this->client->loginUser($user, 'user');
        self::getContainer()->set(WebauthnCredentialRepository::class, $repository);

        $form = $this->client->request('GET', '/profile/')->selectButton('Verbindung zu Strava trennen')->form();
        $this->client->submit($form);

        self::assertResponseRedirects('/profile/');
        self::assertSame('12345', $this->reload()->getStravaId());
        self::assertStringContainsString('Richte zuerst einen Passkey ein', $this->client->followRedirect()->text());
    }

    public function testAccountWithAddressCanDisconnectFacebook(): void
    {
        $user = $this->createOauthUser(email: sprintf('fb-%s@criticalmass.in', bin2hex(random_bytes(4))), facebookId: '999');
        $this->client->loginUser($user, 'user');

        $crawler = $this->client->request('GET', '/profile/');
        $hint = $crawler->filter('#oauth-migration-hint');
        self::assertCount(0, $hint->selectLink('E-Mail-Adresse hinterlegen'));

        $this->client->submit($hint->selectButton('Verbindung zu Facebook trennen')->form());
        self::assertResponseRedirects('/profile/');

        $reloaded = $this->reload();
        self::assertNull($reloaded->getFacebookId());
        self::assertNull($reloaded->getFacebookAccessToken());

        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('#oauth-migration-hint'));
        self::assertStringContainsString('Die Verbindung zu Facebook ist getrennt.', $crawler->text());
    }

    public function testDisconnectNeedsTheCsrfToken(): void
    {
        $user = $this->createOauthUser(email: sprintf('fb-%s@criticalmass.in', bin2hex(random_bytes(4))), facebookId: '999');
        $this->client->loginUser($user, 'user');

        $this->client->request('POST', '/profile/connection/facebook/disconnect', ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('999', $this->reload()->getFacebookId());
    }

    public function testDisconnectIsOnlyPost(): void
    {
        $user = $this->createOauthUser(email: sprintf('fb-%s@criticalmass.in', bin2hex(random_bytes(4))), facebookId: '999');
        $this->client->loginUser($user, 'user');

        $this->client->request('GET', '/profile/connection/facebook/disconnect');

        self::assertResponseStatusCodeSame(405);
    }

    public function testAccountWithoutOauthSeesNoHint(): void
    {
        $this->loginAs($this->client, 'testuser@criticalmass.in');

        $crawler = $this->client->request('GET', '/profile/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#oauth-migration-hint'));
    }

    private function createOauthUser(string $email, ?string $facebookId = null, ?string $stravaId = null): User
    {
        $user = User::forEmail($email)
            ->setUsername('oauth-'.bin2hex(random_bytes(4)))
            ->setEnabled(true)
            ->setFacebookId($facebookId)
            ->setFacebookAccessToken(null === $facebookId ? null : 'fb-token')
            ->setStravaId($stravaId)
            ->setStravaAccessToken(null === $stravaId ? null : 'strava-token');

        $em = $this->em();
        $em->persist($user);
        $em->flush();
        $this->userId = $user->getId();

        return $user;
    }

    private function reload(): User
    {
        $em = $this->em();
        $em->clear();

        return $em->find(User::class, $this->userId);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }
}
