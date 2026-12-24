<?php declare(strict_types=1);

namespace Tests\Security;

use App\Criticalmass\Captcha\CaptchaInterface;
use App\Entity\User;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Tests\Controller\AbstractControllerTestCase;

/**
 * Ein gesperrtes Konto kommt nicht hinein und bekommt keinen Anmeldelink. API-Tokens
 * und verbundene Apps: ApiTokenAccessTest, ConnectedAppsTest.
 */
final class BlockedAccountTest extends AbstractControllerTestCase
{
    private const string EMAIL = 'cyclist@criticalmass.in';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        self::getContainer()->get('cache.rate_limiter')->clear();
        self::getContainer()->get('cache.login_link')->clear();
        self::getContainer()->set(CaptchaInterface::class, new class implements CaptchaInterface {
            public function checkCaptcha(Request $request): bool
            {
                return true;
            }
        });
    }

    protected function tearDown(): void
    {
        $this->block(false);

        parent::tearDown();
    }

    public function testARunningSessionEndsAndTheRememberMeCookieNoLongerWorks(): void
    {
        $this->consumeLoginLink($this->client, $this->link().'&_remember_me=1');
        self::assertTrue($this->isSignedIn());
        $cookie = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($cookie);

        $this->block();
        self::assertFalse($this->isSignedIn());

        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($cookie);
        self::assertFalse($this->isSignedIn());

        // Nach dem Aufheben geht alles wieder.
        $this->block(false);
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($cookie);
        self::assertTrue($this->isSignedIn());
    }

    public function testALoginLinkFromBeforeDoesNotSignIn(): void
    {
        $link = $this->link();
        $this->block();

        $this->consumeLoginLink($this->client, $link);

        self::assertResponseRedirects();
        self::assertFalse($this->isSignedIn());
    }

    public function testNoLoginLinkIsSentAndTheAnswerStaysTheSame(): void
    {
        $this->block();

        $form = $this->client->request('GET', '/login')->filter('input[name="login[email]"]')->closest('form')->form();
        $form['login[email]'] = self::EMAIL;
        $this->client->submit($form);

        self::assertEmailCount(0);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.lead', 'E-Mail mit einem Link');
    }

    public function testAnAccountThatWasNeverEnabledStillSignsIn(): void
    {
        $user = $this->getUser(self::EMAIL);
        $enabled = $user->isEnabled();
        $user->setEnabled(false);
        self::getContainer()->get('doctrine')->getManager()->flush();

        try {
            $this->consumeLoginLink($this->client, $this->link());
            self::assertTrue($this->isSignedIn());
        } finally {
            $this->getUser(self::EMAIL)->setEnabled($enabled);
            self::getContainer()->get('doctrine')->getManager()->flush();
        }
    }

    public function testMigrationMatchesTheMapping(): void
    {
        require_once \dirname(__DIR__, 2).'/migrations/Version20261224152030.php';

        $em = self::getContainer()->get('doctrine')->getManager();
        $connection = $em->getConnection();
        // Ueber den Namen, weil migrations/ nicht im Autoloader steht.
        $class = 'DoctrineMigrations\\Version20261224152030';
        $migration = new $class($connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);
        $migration->down(new Schema());
        $migration->up(new Schema());

        $connection->beginTransaction();

        try {
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement());
            }

            $differences = array_filter(
                (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata()),
                static fn (string $sql): bool => str_contains(strtolower($sql), 'blocked_at'),
            );
        } finally {
            $connection->rollBack();
        }

        self::assertSame([], array_values($differences));
    }

    private function block(bool $blocked = true): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $em->getRepository(User::class)->findOneBy(['email' => self::EMAIL])->setBlockedAt($blocked ? new \DateTimeImmutable() : null);
        $em->flush();
        $em->clear();
    }

    private function link(): string
    {
        return self::getContainer()->get('security.authenticator.login_link_handler.main')
            ->createLoginLink($this->getUser(self::EMAIL), null, null, ['nonce' => bin2hex(random_bytes(8))])
            ->getUrl();
    }

    private function isSignedIn(): bool
    {
        $this->client->request('GET', '/profile/');

        return $this->client->getResponse()->isSuccessful();
    }
}
