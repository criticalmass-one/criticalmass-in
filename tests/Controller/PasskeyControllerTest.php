<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\User;
use App\Entity\WebauthnCredential;
use App\Repository\WebauthnCredentialRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * Passkeys loeschen: Der letzte Anmeldeweg eines Kontos bleibt erhalten.
 */
final class PasskeyControllerTest extends AbstractControllerTestCase
{
    private KernelBrowser $client;
    private ?string $handle = null;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::getContainer()->get('cache.rate_limiter')->clear();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();

        foreach ($em->getRepository(WebauthnCredential::class)->findBy(['userHandle' => $this->handle]) as $credential) {
            $em->remove($credential);
        }

        $user = $em->getRepository(User::class)->findOneBy(['webauthnUserHandle' => $this->handle]);

        if (null !== $user) {
            $em->remove($user);
        }

        $em->flush();

        parent::tearDown();
    }

    public function testTheOnlyWayInIsKept(): void
    {
        $this->signInAccount();
        $this->addPasskey();
        $this->addPasskey();

        $this->deleteFirstPasskey();
        self::assertSame(1, $this->passkeys());

        $this->deleteFirstPasskey();
        self::assertSame(1, $this->passkeys());
        self::assertStringContainsString('dein einziger Anmeldeweg', $this->client->followRedirect()->text());
    }

    public function testTheLastPasskeyCanBeDeletedWithAnAddress(): void
    {
        $this->signInAccount(email: sprintf('passkey-%s@example.org', bin2hex(random_bytes(4))));
        $this->addPasskey();

        $this->deleteFirstPasskey();

        self::assertSame(0, $this->passkeys());
    }

    public function testTheLastPasskeyCanBeDeletedWithALinkedAccount(): void
    {
        $this->signInAccount(stravaId: 'passkey-'.bin2hex(random_bytes(4)));
        $this->addPasskey();

        $this->deleteFirstPasskey();

        self::assertSame(0, $this->passkeys());
    }

    public function testTheAccountIsToldAboutANewPasskey(): void
    {
        $email = sprintf('passkey-%s@example.org', bin2hex(random_bytes(4)));
        $this->signInAccount(email: $email);

        $this->addPasskey();

        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertEmailAddressContains($mail, 'To', $email);
        self::assertStringContainsString('Passkey', (string) $mail->getSubject());
        self::assertStringContainsString('/profile/passkeys', (string) $mail->getHtmlBody());
    }

    public function testAccountsWithoutAnAddressGetNoMail(): void
    {
        $this->signInAccount(stravaId: 'passkey-'.bin2hex(random_bytes(4)));

        $this->addPasskey();

        self::assertEmailCount(0);
        self::assertSame(1, $this->passkeys());
    }

    private function signInAccount(?string $email = null, ?string $stravaId = null): void
    {
        $user = (new User())->setUsername('passkey-'.bin2hex(random_bytes(4)));
        $user->setStravaId($stravaId);

        if (null !== $email) {
            $user->setEmail($email);
        }

        $this->handle = $user->ensureWebauthnUserHandle();
        $this->em()->persist($user);
        $this->em()->flush();
        $this->client->loginUser($user, 'user');
    }

    private function addPasskey(): void
    {
        /** @var WebauthnCredentialRepository $repository */
        $repository = $this->em()->getRepository(WebauthnCredential::class);
        $repository->saveCredentialRecord(CredentialRecord::create(
            random_bytes(32),
            'public-key',
            ['internal'],
            'none',
            EmptyTrustPath::create(),
            Uuid::fromString('00000000-0000-0000-0000-000000000000'),
            random_bytes(77),
            (string) $this->handle,
            0,
        ));
    }

    private function deleteFirstPasskey(): void
    {
        $crawler = $this->client->request('GET', '/profile/passkeys');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[action$="/delete"]')->first()->form());
        self::assertResponseRedirects('/profile/passkeys');
    }

    private function passkeys(): int
    {
        $this->em()->clear();

        return $this->em()->getRepository(WebauthnCredential::class)->count(['userHandle' => $this->handle]);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get('doctrine')->getManager();
    }
}
