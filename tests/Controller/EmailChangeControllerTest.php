<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Mime\Email;

final class EmailChangeControllerTest extends AbstractControllerTestCase
{
    private const string OLD = 'testuser@criticalmass.in';
    private const string OTHER = 'admin@criticalmass.in';

    private KernelBrowser $client;
    private string $new;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->new = sprintf('neu-%s@criticalmass.in', bin2hex(random_bytes(6)));

        // Der Ratenbegrenzer ueberdauert einen Testlauf.
        self::getContainer()->get('cache.rate_limiter')->clear();
        $this->loginAs($this->client, self::OLD);
    }

    protected function tearDown(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $em->getRepository(User::class)->findOneBy(['email' => $this->new])?->setEmail(self::OLD);
        $em->flush();

        parent::tearDown();
    }

    public function testAddressChangesOnlyAfterConfirmation(): void
    {
        $this->submitEmail($this->new);

        self::assertResponseRedirects('/profile/');
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(), 'To', $this->new);
        $link = $this->linkFromMail();
        self::assertStringNotContainsString($this->new, $link);
        self::assertSame(1, $this->accounts(self::OLD));
        self::assertSame(0, $this->accounts($this->new));

        $crawler = $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($this->new, $crawler->text());
        self::assertSame(0, $this->accounts($this->new));

        $this->client->submit($crawler->selectButton('Bestätigen')->form());
        self::assertResponseRedirects('/profile/');
        // Der Zaehler laeuft ueber alle Anfragen des Tests.
        self::assertEmailCount(2);
        self::assertEmailAddressContains(self::getMailerMessage(1), 'To', self::OLD);
        self::assertSame(1, $this->accounts($this->new));
        self::assertSame(0, $this->accounts(self::OLD));

        // Die Sitzung bleibt bestehen, der Link gilt nur einmal.
        $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $link);
        self::assertResponseRedirects('/profile/');
    }

    public function testLinkIsUselessInAnotherAccount(): void
    {
        $this->submitEmail($this->new);
        $link = $this->linkFromMail();

        $this->loginAs($this->client, self::OTHER);
        $this->client->request('GET', $link);
        self::assertResponseRedirects('/profile/');

        $this->client->request('POST', $link, ['confirm_email' => []]);
        self::assertResponseRedirects('/profile/');

        self::assertSame(0, $this->accounts($this->new));
        self::assertSame(1, $this->accounts(self::OTHER));
    }

    public function testConfirmationNeedsTheCsrfToken(): void
    {
        $this->submitEmail($this->new);
        $link = $this->linkFromMail();

        $this->client->request('POST', $link, ['confirm_email' => ['_token' => 'falsch']]);

        self::assertSame(0, $this->accounts($this->new));
    }

    public function testExistingAddressIsNeitherTakenOverNorRevealed(): void
    {
        $this->submitEmail(mb_strtoupper(self::OTHER));

        // Dieselbe Antwort wie bei einer freien Adresse, aber kein Link.
        self::assertResponseRedirects('/profile/');
        self::assertEmailCount(1);
        self::assertStringNotContainsString('/profile/email/confirm/', $this->mailBody());
        self::assertSame(1, $this->accounts(self::OLD));
    }

    public function testAddressTakenInTheMeantimeIsRefused(): void
    {
        $this->submitEmail($this->new);
        $crawler = $this->client->request('GET', $this->linkFromMail());

        $em = self::getContainer()->get('doctrine')->getManager();
        $other = $em->getRepository(User::class)->findOneBy(['email' => self::OTHER]);
        $other->setEmail(mb_strtoupper($this->new));
        $em->flush();

        try {
            $this->client->submit($crawler->selectButton('Bestätigen')->form());
            self::assertResponseRedirects('/profile/');
            self::assertSame(1, $this->accounts(self::OLD));
        } finally {
            $em = self::getContainer()->get('doctrine')->getManager();
            $em->getRepository(User::class)->find($other->getId())->setEmail(self::OTHER);
            $em->flush();
        }
    }

    public function testInvalidAndUnchangedAddressesAreRejected(): void
    {
        foreach (['', 'keine-adresse', self::OLD] as $email) {
            $this->submitEmail($email);
            self::assertResponseStatusCodeSame(422);
            self::assertEmailCount(0);
        }
    }

    public function testTheNumberOfMailsIsLimited(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->submitEmail($i.$this->new);
            self::assertResponseRedirects('/profile/');
        }

        $this->submitEmail('6'.$this->new);
        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(5);
    }

    public function testSpellingsOfTheSameMailboxShareTheLimit(): void
    {
        $limiter = self::getContainer()->get('limiter.email_change_address')->create('email-'.hash('sha256', $this->new));
        self::assertTrue($limiter->consume(40)->isAccepted());

        $this->submitEmail(str_replace('@', '+zusatz@', mb_strtoupper($this->new)));
        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(0);
    }

    public function testTheNumberOfMailsPerDayIsLimited(): void
    {
        $limiter = self::getContainer()->get('limiter.email_change_daily')->create('user-'.$this->getUser(self::OLD)->getId());

        for ($i = 0; $i < 9; ++$i) {
            $limiter->consume();
        }

        $this->submitEmail($this->new);
        self::assertResponseRedirects('/profile/');
        $this->submitEmail('2'.$this->new);
        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(1);
    }

    public function testLoginIsRequired(): void
    {
        $this->client->getCookieJar()->clear();

        foreach (['/profile/email', '/profile/email/confirm/'.str_repeat('a', 64)] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects();
            self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
        }
    }

    private function submitEmail(string $email): void
    {
        $crawler = $this->client->request('GET', '/profile/email');
        $this->client->submit($crawler->selectButton('Speichern')->form(['user_email[email]' => $email]));
    }

    private function linkFromMail(): string
    {
        self::assertSame(1, preg_match('#https?://[^/"]+(/profile/email/confirm/[0-9a-f]{64})#', $this->mailBody(), $match));

        return $match[1];
    }

    private function mailBody(): string
    {
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);

        return (string) $message->getHtmlBody();
    }

    private function accounts(string $email): int
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(User::class)->count(['email' => $email]);
    }

    public function testOneAccountDoesNotBlockAnAddressForOthers(): void
    {
        $this->loginAs($this->client, self::OTHER);

        for ($i = 0; $i < 5; ++$i) {
            $this->submitEmail($this->new);
            self::assertResponseRedirects('/profile/');
        }

        $this->loginAs($this->client, self::OLD);
        $this->submitEmail($this->new);
        self::assertResponseRedirects('/profile/');
    }
}
