<?php declare(strict_types=1);

namespace Tests\Security;

use App\Criticalmass\Captcha\CaptchaInterface;
use App\Entity\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Tests\Controller\AbstractControllerTestCase;

/**
 * Sicherheitspruefung F21 und F24: das Login-Formular.
 *
 * F21: Die Adresse wird geprueft und normalisiert, bevor sie Kennung, Empfaenger
 * oder Drossel-Schluessel wird.
 * F24: Wer mit fremder Adresse Links anfordert, sperrt den Kontoinhaber nicht vom
 * Mail-Login aus.
 */
final class LoginMailAbuseTest extends AbstractControllerTestCase
{
    private const string EXISTING = 'cyclist@criticalmass.in';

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

    /**
     * Fordert einen Anmeldelink an und liefert die Mails dieses einen Requests.
     *
     * @return list<TemplatedEmail>
     */
    private function requestLink(string $email, string $ip = '10.0.0.1'): array
    {
        $this->client->setServerParameter('REMOTE_ADDR', $ip);
        $crawler = $this->client->request('GET', '/login');

        $form = $crawler->filter('input[name="login[email]"]')->closest('form')->form();
        $form['login[email]'] = $email;

        $before = \count(self::getMailerMessages());
        $this->client->submit($form);

        return array_values(array_slice(array_filter(
            self::getMailerMessages(),
            static fn ($mail): bool => $mail instanceof TemplatedEmail,
        ), $before));
    }

    private function userCount(): int
    {
        return (int) self::getContainer()->get('doctrine')->getRepository(User::class)->count([]);
    }

    public function testADisplayNameWithAnotherAddressIsRejected(): void
    {
        $mails = $this->requestLink('kontakt@adfc.example <angreifer@example.com>');

        self::assertSame([], $mails, 'Frueher ging der Link an die Adresse in den spitzen Klammern.');
        self::assertResponseRedirects('/login');
    }

    public function testAnEmptyAddressIsRejectedWithoutError(): void
    {
        $mails = $this->requestLink('');

        self::assertSame([], $mails);
        self::assertResponseRedirects('/login');
    }

    public function testAnExistingAccountIsFoundInAnySpelling(): void
    {
        $users = $this->userCount();
        $mails = $this->requestLink('  CycList@CriticalMass.IN ');

        self::assertCount(1, $mails);
        self::assertSame(self::EXISTING, $mails[0]->getTo()[0]->getAddress());

        // Der Link gehoert zum bestehenden Konto: Einloesen legt kein zweites an.
        $this->consumeLoginLink($this->client, $this->linkFrom($mails[0]));

        self::assertSame($users, $this->userCount());
    }

    public function testAccountsWithUppercaseAddressesAreStillFound(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $user = User::forEmail('Gross.Geschrieben@Example.org');
        $em->persist($user);
        $em->flush();

        $mails = $this->requestLink('gross.geschrieben@example.org');

        self::assertCount(1, $mails);
        self::assertSame('Gross.Geschrieben@Example.org', $mails[0]->getTo()[0]->getAddress());
    }

    public function testNewAccountsAreCreatedWithTheNormalizedAddress(): void
    {
        $address = 'Neu.' . uniqid() . '@Example.org';
        $mails = $this->requestLink($address);

        self::assertCount(1, $mails);
        $this->consumeLoginLink($this->client, $this->linkFrom($mails[0]));

        $user = self::getContainer()->get('doctrine')->getRepository(User::class)->findOneBy(['email' => mb_strtolower($address)]);
        self::assertInstanceOf(User::class, $user);
    }

    public function testRequestsFromAnotherAddressDoNotLockTheOwnerOut(): void
    {
        // Der Angreifer schoepft den Zaehler fuer die Adresse des Opfers aus. Vorher
        // galt der fuer alle; fuenf Anfragen sperrten den Inhaber 15 Minuten aus.
        for ($i = 0; $i < 5; ++$i) {
            $this->requestLink(self::EXISTING, '192.0.2.10');
        }

        self::assertSame([], $this->requestLink(self::EXISTING, '192.0.2.10'), 'Den Angreifer selbst bremst die Drossel.');

        $mails = $this->requestLink(self::EXISTING, '198.51.100.7');

        self::assertCount(1, $mails, 'Der Kontoinhaber bekommt seinen Link trotzdem.');
        self::assertSame(self::EXISTING, $mails[0]->getTo()[0]->getAddress());
    }

    public function testExistingAccountsHaveOnlyAGenerousDailyCapPerAddress(): void
    {
        for ($i = 1; $i <= 12; ++$i) {
            self::assertCount(1, $this->requestLink(self::EXISTING, '203.0.113.' . $i), sprintf('Anfrage %d', $i));
        }

        // Ueber die Tagesgrenze hinaus geht keine Mail mehr raus, egal von wo und
        // in welcher Gross- und Kleinschreibung -- die Antwort bleibt dieselbe.
        $limiter = self::getContainer()->get('limiter.login_email_account')->create(self::EXISTING);
        while ($limiter->consume()->isAccepted()) {
        }

        self::assertSame([], $this->requestLink(strtoupper(self::EXISTING), '198.51.100.200'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.lead', 'E-Mail mit einem Link');
    }

    public function testAccountsDifferingOnlyInCaseStayReachableByTheirExactSpelling(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $local = 'dublette.' . uniqid();
        $older = User::forEmail(ucfirst($local) . '@Example.org');
        $em->persist($older);
        $em->flush();
        $newer = User::forEmail($local . '@example.org');
        $em->persist($newer);
        $em->flush();

        $mails = $this->requestLink(ucfirst($local) . '@Example.org');
        self::assertCount(1, $mails);
        self::assertSame($older->getEmail(), $mails[0]->getTo()[0]->getAddress(), 'Exakte Schreibweise trifft das aeltere Konto.');

        $mails = $this->requestLink($local . '@example.org', '10.0.0.2');
        self::assertCount(1, $mails);
        self::assertSame($newer->getEmail(), $mails[0]->getTo()[0]->getAddress());

        // Eine dritte Schreibweise nimmt das aelteste Konto.
        $mails = $this->requestLink(strtoupper($local) . '@EXAMPLE.ORG', '10.0.0.3');
        self::assertCount(1, $mails);
        self::assertSame($older->getEmail(), $mails[0]->getTo()[0]->getAddress());
    }

    public function testAddressesWithoutAccountGetOnlyALimitedNumberOfLinksPerDay(): void
    {
        $address = 'postfach.' . uniqid() . '@example.org';

        for ($i = 1; $i <= 10; ++$i) {
            self::assertCount(1, $this->requestLink($address, '203.0.113.' . $i), sprintf('Anfrage %d', $i));
        }

        // Andere Schreibweisen desselben Postfachs zaehlen mit.
        $mails = $this->requestLink(str_replace('@', '+extra@', strtoupper($address)), '203.0.113.99');

        self::assertSame([], $mails);
        // Dieselbe Antwort wie bei einem verschickten Link: verraet nicht, ob es ein Konto gibt.
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.lead', 'E-Mail mit einem Link');
    }

    public function testTheCapAcrossAllNewAddressesNeverStopsAccounts(): void
    {
        $limiter = self::getContainer()->get('limiter.login_email_new_address_global')->create('all');

        while ($limiter->consume(50)->isAccepted()) {
        }

        self::assertSame([], $this->requestLink('neu.' . uniqid() . '@example.org'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.lead', 'E-Mail mit einem Link');

        self::assertCount(1, $this->requestLink(self::EXISTING, '10.0.0.2'));
    }

    public function testOneNetworkGetsOnlyALimitedNumberOfLinksForNewAddressesPerDay(): void
    {
        $limiter = self::getContainer()->get('limiter.login_email_new_address_network')->create('10.0.0.1');

        while ($limiter->consume()->isAccepted()) {
        }

        $global = self::getContainer()->get('limiter.login_email_new_address_global')->create('all');
        $before = $global->consume(0)->getRemainingTokens();

        self::assertSame([], $this->requestLink('neu.' . uniqid() . '@example.org'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.lead', 'E-Mail mit einem Link');
        self::assertSame($before, $global->consume(0)->getRemainingTokens(), 'Zaehlt nicht fuer die gemeinsame Grenze.');

        self::assertCount(1, $this->requestLink('neu.' . uniqid() . '@example.org', '10.0.0.2'), 'Andere Netze sind nicht betroffen.');
        self::assertCount(1, $this->requestLink(self::EXISTING), 'Konten auch nicht.');
    }

    public function testDotVariantsOfAGmailAddressShareTheDailyLimit(): void
    {
        $local = 'postfach' . bin2hex(random_bytes(4));

        for ($i = 1; $i <= 10; ++$i) {
            // Jede Anfrage mit anderer Punktsetzung; Gmail stellt alle zu.
            $variant = substr($local, 0, $i) . '.' . substr($local, $i);
            self::assertCount(1, $this->requestLink($variant . '@gmail.com', '203.0.113.' . $i), sprintf('Anfrage %d', $i));
        }

        self::assertSame([], $this->requestLink($local . '@googlemail.com', '203.0.113.99'));
    }

    private function linkFrom(TemplatedEmail $mail): string
    {
        $html = (string) $mail->getHtmlBody();
        self::assertMatchesRegularExpression('~href="([^"]*login_check[^"]*)"~', $html);
        preg_match('~href="([^"]*login_check[^"]*)"~', $html, $match);

        return html_entity_decode($match[1]);
    }

    public function testManySmallNetworksOfOneProviderRangeShareALimit(): void
    {
        // 60 am Tag je /48, hier aus lauter verschiedenen /64.
        $limiter = self::getContainer()->get('limiter.login_email_new_address_wide_network')->create('2001:db8:7::/48');
        self::assertSame(60, $limiter->consume(0)->getLimit());
        $limiter->consume(59);

        self::assertCount(1, $this->requestLink('neu.' . uniqid() . '@example.org', '2001:db8:7:1::1'));

        $global = self::getContainer()->get('limiter.login_email_new_address_global')->create('all');
        $before = $global->consume(0)->getRemainingTokens();

        self::assertSame([], $this->requestLink('neu.' . uniqid() . '@example.org', '2001:db8:7:2::1'));
        self::assertResponseIsSuccessful();
        self::assertSame($before, $global->consume(0)->getRemainingTokens(), 'Zaehlt nicht fuer die gemeinsame Grenze.');

        self::assertCount(1, $this->requestLink('neu.' . uniqid() . '@example.org', '2001:db8:8:1::1'), 'Andere Netze sind nicht betroffen.');
        self::assertCount(1, $this->requestLink(self::EXISTING, '2001:db8:7:3::1'), 'Konten auch nicht.');
    }
}
