<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Design\DesignChoice;
use App\Entity\ApiToken;
use App\Entity\Participation;
use App\Entity\Ride;
use App\Entity\User;
use App\Entity\WebauthnCredential;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Tests\Controller\AbstractControllerTestCase;
use Twig\Environment;

/**
 * Schutzfunktionen des Kontos in der neuen Ansicht (Prüfbericht D41). Alle Änderungen
 * laufen in einer Transaktion, die am Ende zurückrollt.
 */
final class AccountSecurityTest extends AbstractControllerTestCase
{
    private const string EMAIL = 'testuser@criticalmass.in';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['FEATURE_DESIGN_V2'] = 'true';

        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->client->getCookieJar()->set(new Cookie(DesignChoice::COOKIE, DesignChoice::V2));
        $this->em()->getConnection()->beginTransaction();

        // Beide ueberdauern sonst den Testlauf.
        self::getContainer()->get('cache.rate_limiter')->clear();
        self::getContainer()->get('cache.login_link')->clear();
    }

    protected function tearDown(): void
    {
        $this->em()->getConnection()->rollBack();
        unset($_ENV['FEATURE_DESIGN_V2']);

        parent::tearDown();
    }

    public function testTheAccountPageLinksEverySafeguard(): void
    {
        $this->loginAs($this->client, self::EMAIL);

        $main = $this->client->request('GET', '/profile/')->filter('.cm-main');

        self::assertSelectorExists('body.cm-v2');

        foreach (['/profile/connected-apps', '/profile/api-tokens', '/profile/export', '/profile/passkeys', '/profile/jahr'] as $path) {
            self::assertGreaterThan(0, $main->filter(sprintf('.cm-card a[href="%s"]', $path))->count(), $path);
        }

        self::assertCount(0, $main->filter('#oauth-migration-hint'));
        self::assertCount(0, $main->filter('a[href$="/moderation/reports"]'));

        $this->client->submit($main->selectButton('Auf allen anderen Geräten abmelden')->form());
        self::assertResponseRedirects('/profile/');
    }

    public function testAdministratorsReachTheModerationPagesOnPhonesToo(): void
    {
        $this->loginAs($this->client, 'admin@criticalmass.in');

        $links = $this->client->request('GET', '/profile/')->filter('.cm-main .cm-rail-m a')->extract(['href']);

        foreach (['/moderation/reports', '/moderation/fotos', '/moderation/api-tokens'] as $path) {
            self::assertContains($path, $links);
        }
    }

    public function testStravaCanBeDisconnected(): void
    {
        $this->changeUser(static fn (User $user) => $user->setStravaId('4711'));
        $this->loginAs($this->client, self::EMAIL);

        $hint = $this->client->request('GET', '/profile/')->filter('#oauth-migration-hint');
        self::assertStringContainsString('Strava', $hint->text());

        $this->client->submit($hint->selectButton('Verbindung zu Strava trennen')->form());

        self::assertResponseRedirects('/profile/');
        self::assertNull($this->reloadedUser()->getStravaId());
    }

    public function testAnAccountWithoutAnotherWayInCannotDisconnect(): void
    {
        $user = User::forEmail('')->setUsername('oauth-' . bin2hex(random_bytes(4)))->setEnabled(true)->setStravaId('4712');
        $this->em()->persist($user);
        $this->em()->flush();
        $this->client->loginUser($user, 'user');

        $crawler = $this->client->request('GET', '/profile/');
        $hint = $crawler->filter('#oauth-migration-hint');

        self::assertCount(1, $hint->selectLink('Passkey einrichten'));
        self::assertCount(1, $hint->selectLink('E-Mail-Adresse hinterlegen'));
        self::assertCount(0, $hint->filter('form'));
        self::assertStringContainsString('Noch keine hinterlegt', $crawler->filter('.cm-main')->text());
    }

    public function testARememberedDeviceIsSentToAFreshLogin(): void
    {
        $this->changeUser(static fn (User $user) => $user->setStravaId('4711'));
        $this->createPasskey();
        $this->consumeLoginLink($this->client, $this->loginLink() . '&_remember_me=1');
        $this->client->getCookieJar()->expire('MOCKSESSID');

        $crawler = $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();

        foreach (['Auf allen anderen Geräten abmelden', 'Verbindung zu Strava trennen'] as $label) {
            self::assertCount(0, $crawler->selectButton($label), $label);
            self::assertSame('/profile/reauthenticate/profile', $crawler->selectLink($label)->attr('href'));
        }

        $crawler = $this->client->request('GET', '/profile/passkeys');
        self::assertSelectorNotExists('[data-action="passkey#register"]');
        self::assertCount(0, $crawler->filter('form[action*="/delete"]'));
        self::assertCount(2, $crawler->filter('a[href="/profile/reauthenticate/passkeys"]'));

        $this->client->request('GET', '/profile/api-tokens');
        self::assertSelectorNotExists('form[name="api_token"]');
        self::assertSelectorExists('a[href="/profile/reauthenticate/api-tokens"]');
    }

    public function testAPasskeyCanBeDeleted(): void
    {
        $id = $this->createPasskey();
        $this->loginAs($this->client, self::EMAIL);

        $crawler = $this->client->request('GET', '/profile/passkeys');
        $this->client->submit($crawler->filter(sprintf('form[action$="/profile/passkeys/%d/delete"]', $id))->form());

        self::assertResponseRedirects();
        $this->em()->clear();
        self::assertNull($this->em()->find(WebauthnCredential::class, $id));
    }

    public function testAnApiTokenIsShownOnceAndCanBeRevoked(): void
    {
        $this->loginAs($this->client, self::EMAIL);
        $crawler = $this->client->request('GET', '/profile/api-tokens');

        $form = $crawler->selectButton('Token beantragen')->form();
        $values = $form->getPhpValues();
        $values['api_token']['name'] = 'Neue Ansicht';
        $values['api_token']['purpose'] = 'Test';
        $values['api_token']['requestedScopes'] = [$crawler->filter('input[name="api_token[requestedScopes][]"]')->attr('value')];
        $this->client->request('POST', '/profile/api-tokens', $values);
        self::assertResponseRedirects('/profile/api-tokens');

        $crawler = $this->client->followRedirect();
        $plainToken = (string) $crawler->filter('#api-token-plain')->attr('value');
        self::assertStringStartsWith('cm_', $plainToken);

        $token = $this->em()->getRepository(ApiToken::class)->findOneBy(['tokenHash' => ApiToken::hash($plainToken)]);
        self::assertInstanceOf(ApiToken::class, $token);

        $crawler = $this->client->request('GET', '/profile/api-tokens');
        self::assertStringNotContainsString($plainToken, $crawler->html());

        $entry = $crawler->filter('#api-token-' . $token->getId());
        self::assertStringContainsString('wartet auf Freigabe', $entry->text());
        self::assertCount(1, $entry->filter('form[data-controller="confirm-submit"]'));
        $this->client->submit($entry->selectButton('Widerrufen')->form());

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('widerrufen', $crawler->filter('#api-token-' . $token->getId())->text());
        self::assertCount(0, $crawler->filter('#api-token-' . $token->getId() . ' form'));
    }

    public function testTheDataExportDownloads(): void
    {
        $this->loginAs($this->client, self::EMAIL);

        $crawler = $this->client->request('GET', '/profile/export');
        $this->client->submit($crawler->selectButton('Daten herunterladen')->form());

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/zip');
    }

    public function testTheEmailAddressChangesOnTheConfirmationPage(): void
    {
        $new = sprintf('neu-%s@criticalmass.in', bin2hex(random_bytes(6)));
        $id = $this->getUser(self::EMAIL)->getId();
        $this->loginAs($this->client, self::EMAIL);

        $crawler = $this->client->request('GET', '/profile/email');
        $this->client->submit($crawler->selectButton('Speichern')->form(['user_email[email]' => $new]));
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame(1, preg_match('#https?://[^/"]+(/profile/email/confirm/[0-9a-f]{64})#', (string) $message->getHtmlBody(), $match));

        $crawler = $this->client->request('GET', $match[1]);
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorTextContains('.cm-acc-form', $new);
        $this->client->submit($crawler->selectButton('Bestätigen')->form());

        self::assertResponseRedirects('/profile/');
        $this->em()->clear();
        self::assertSame($new, $this->em()->find(User::class, $id)?->getEmail());
    }

    public function testTheLoginLinkNeedsAConfirmation(): void
    {
        $crawler = $this->client->request('GET', $this->loginLink());

        self::assertSelectorExists('body.cm-v2 .cm-solo');
        self::assertSelectorTextContains('.cm-login', self::EMAIL);
        $form = $crawler->selectButton('Anmelden')->form();

        $this->client->request('GET', '/profile/');
        self::assertResponseRedirects();

        $this->client->submit($form);
        $this->client->request('GET', '/profile/');
        self::assertResponseIsSuccessful();
    }

    #[DataProvider('logoutPages')]
    public function testSigningOutIsAPost(string $page): void
    {
        $this->loginAs($this->client, self::EMAIL);

        $crawler = $this->client->request('GET', $page);
        self::assertCount(0, $crawler->filter('a[href$="/logout"]'));
        $this->client->submit($crawler->selectButton('Abmelden')->form(), [], ['HTTP_SEC_FETCH_SITE' => 'same-origin']);

        $this->client->request('GET', '/profile/');
        self::assertResponseRedirects();
    }

    /** @return iterable<string, array{string}> */
    public static function logoutPages(): iterable
    {
        yield 'Kontoseite' => ['/profile/'];
        yield 'Link auf /logout' => ['/logout'];
    }

    public function testTheProfilePhotoCanBeRemoved(): void
    {
        $this->loginAs($this->client, self::EMAIL);
        $this->client->request('GET', '/profile/profilephoto');
        self::assertSelectorNotExists('#profile-photo-remove');

        $name = sprintf('profile-%s.png', bin2hex(random_bytes(6)));
        $photos = self::getContainer()->get('oneup_flysystem.flysystem_user_photo_filesystem');
        $photos->write($name, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
        $this->changeUser(static fn (User $user) => $user->setImageName($name));

        try {
            $crawler = $this->client->request('GET', '/profile/profilephoto');
            $this->client->submit($crawler->filter('#profile-photo-remove')->form());

            self::assertResponseRedirects('/profile/profilephoto');
            self::assertFalse($photos->fileExists($name));
            self::assertNull($this->reloadedUser()->getImageName());
        } finally {
            if ($photos->fileExists($name)) {
                $photos->delete($name);
            }
        }
    }

    public function testParticipationsChangeByForm(): void
    {
        $id = $this->createParticipation();
        $this->loginAs($this->client, self::EMAIL);

        $this->client->submit($this->participationForm($id, 'Dabei'));
        self::assertResponseRedirects('/profile/participation/list');
        self::assertTrue($this->participation($id)?->getGoingYes());

        $this->client->submit($this->participationForm($id, 'Nicht dabei'));
        self::assertTrue($this->participation($id)->getGoingNo());

        $this->client->submit($this->participationForm($id, 'Löschen'));
        self::assertNull($this->participation($id));
    }

    public function testADisabledRideOffersNoConfirmation(): void
    {
        $id = $this->createParticipation();
        $this->participation($id)?->getRide()?->setEnabled(false);
        $this->em()->flush();
        $this->loginAs($this->client, self::EMAIL);

        $buttons = $this->participationRow($id)->filter('button')->each(static fn (Crawler $button): string => $button->text());

        self::assertSame(['Nicht dabei', 'Löschen'], $buttons);
    }

    public function testRideTimesAreLocal(): void
    {
        $id = $this->createParticipation();
        $ride = $this->participation($id)?->getRide();
        self::assertInstanceOf(Ride::class, $ride);
        $local = \DateTimeImmutable::createFromInterface($ride->getDateTime())->setTimezone(new \DateTimeZone($ride->getCity()->getTimezone()));
        self::assertNotSame($ride->getDateTime()->format('H:i'), $local->format('H:i'));
        $this->loginAs($this->client, self::EMAIL);

        self::assertStringContainsString($local->format('H:i'), $this->participationRow($id)->text());
    }

    public function testTheFirstRideCarriesItsLocalDate(): void
    {
        $id = $this->createParticipation(true);
        $ride = $this->participation($id)?->getRide();
        self::assertInstanceOf(Ride::class, $ride);
        // 01:00 UTC am 2. Mai 2010 ist in New York noch der 1. Mai.
        $ride->getCity()->setTimezone('America/New_York');
        $ride->setDateTime(new \DateTime('2010-05-02 01:00:00', new \DateTimeZone('UTC')));
        $this->em()->flush();
        $this->loginAs($this->client, self::EMAIL);

        $this->client->request('GET', '/profile/participation/list');

        self::assertSelectorTextContains('#table .cm-acc-streaks', 'seit 01.05.2010');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function accountForms(): iterable
    {
        yield 'Benutzername' => ['/profile/username', 'username'];
        yield 'E-Mail-Adresse' => ['/profile/email', 'user_email'];
        yield 'Profilfarbe' => ['/profile/color', 'profile_color'];
        yield 'API-Token' => ['/profile/api-tokens', 'api_token'];
    }

    #[DataProvider('accountForms')]
    public function testAnExpiredFormSaysSo(string $path, string $name): void
    {
        $this->loginAs($this->client, self::EMAIL);

        $form = $this->client->request('GET', $path)->filter(sprintf('form[name="%s"]', $name))->form();
        $this->client->submit($form, [$name . '[_token]' => 'abgelaufen']);

        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorTextContains(sprintf('form[name="%s"] .alert', $name), 'CSRF');
    }

    public function testTheYearReviewListsTheRides(): void
    {
        $id = $this->createParticipation(yes: true);
        $ride = $this->participation($id)?->getRide();
        self::assertInstanceOf(Ride::class, $ride);
        $this->loginAs($this->client, self::EMAIL);

        $this->client->request('GET', '/profile/jahr/' . $ride->getDateTime()->format('Y'));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertSelectorExists('body.cm-v2');
        self::assertSelectorCount(12, '#user-year-review-months li');
        self::assertSelectorTextContains('#user-year-review-rides', (string) $ride->getTitle());
        self::assertSelectorExists('#user-year-review-image a[download][href$=".png"]');
    }

    /** Der Import ist abgeschaltet, darum ohne Controller gerendert. */
    public function testTheStravaImportRendersWithThePrivacyHint(): void
    {
        $user = $this->getUser(self::EMAIL);
        $request = Request::create('/');
        $request->cookies->set(DesignChoice::COOKIE, DesignChoice::V2);
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'user', $user->getRoles()));

        $twig = self::getContainer()->get(Environment::class);
        $ride = $this->em()->getRepository(Ride::class)->findOneBy([]);

        $list = new Crawler($twig->render('Strava/list.html.twig', ['ride' => $ride, 'activities' => []]));
        self::assertCount(1, $list->filter('body.cm-v2'));
        self::assertStringContainsString('sofort öffentlich sichtbar', $list->filter('.cm-main')->text());

        $auth = new Crawler($twig->render('Strava/auth.html.twig', ['ride' => $ride, 'authorizationUrl' => 'https://www.strava.com/oauth/authorize']));
        self::assertCount(1, $auth->filter('body.cm-v2'));
        self::assertCount(1, $auth->filter('a.cm-strava-connect[href*="strava.com"]'));
    }

    /** @return iterable<string, array{string}> */
    public static function privateTemplates(): iterable
    {
        $templates = ['Forum/subscriptions.html.twig', 'Participation/list.html.twig', 'security/login_link_confirm.html.twig'];
        $directories = '#^(ApiToken|ConnectedApps|OAuth2|Profile|ProfileColor|ProfileManagement|ProfilePhoto|Strava)/#';

        foreach ((new Finder())->files()->in(\dirname(__DIR__, 3) . '/templates/v2')->path($directories)->contains('{% extends ') as $file) {
            $templates[] = $file->getRelativePathname();
        }

        foreach ($templates as $template) {
            yield $template => [$template];
        }
    }

    #[DataProvider('privateTemplates')]
    public function testPrivatePagesDoNotLoadAnalytics(string $template): void
    {
        self::assertSame('', trim(self::getContainer()->get(Environment::class)->load('v2/' . $template)->renderBlock('analytics')));
    }

    private function participationForm(int $id, string $label): Form
    {
        return $this->participationRow($id)->selectButton($label)->form();
    }

    private function participationRow(int $id): Crawler
    {
        $crawler = $this->client->request('GET', '/profile/participation/list');
        self::assertSelectorExists('body.cm-v2');

        return $crawler->filter(sprintf('tr:has(form[action="/profile/participation/%d/delete"])', $id));
    }

    private function createParticipation(bool $yes = false): int
    {
        $ride = $this->em()->getRepository(Ride::class)->findOneBy(['enabled' => true], ['dateTime' => 'DESC']);
        $user = $this->getUser(self::EMAIL);

        // Je Konto und Tour gibt es nur eine Teilnahme.
        $this->em()->createQuery('DELETE FROM ' . Participation::class . ' p WHERE p.ride = :ride AND p.user = :user')
            ->execute(['ride' => $ride, 'user' => $user]);

        $participation = (new Participation())->setRide($ride)->setUser($user)->setGoingYes($yes)->setGoingMaybe(!$yes)->setGoingNo(false);
        $this->em()->persist($participation);
        $this->em()->flush();

        return (int) $participation->getId();
    }

    private function participation(int $id): ?Participation
    {
        $this->em()->clear();

        return $this->em()->find(Participation::class, $id);
    }

    private function changeUser(\Closure $change): void
    {
        $change($this->getUser(self::EMAIL));
        $this->em()->flush();
    }

    private function reloadedUser(): User
    {
        $this->em()->clear();

        return $this->getUser(self::EMAIL);
    }

    private function loginLink(): string
    {
        return self::getContainer()->get('security.authenticator.login_link_handler.main')
            ->createLoginLink($this->getUser(self::EMAIL), null, null, ['nonce' => bin2hex(random_bytes(8))])->getUrl();
    }

    private function createPasskey(): int
    {
        return (int) $this->em()->getConnection()->fetchOne(
            "INSERT INTO webauthn_credential (publickeycredentialid, type, transports, attestationtype, trustpath, aaguid, credentialpublickey, userhandle, counter, name, createdat, user_id)
             VALUES (?, 'public-key', '[]', 'none', '[]', '00000000-0000-0000-0000-000000000000', 'Zm9v', ?, 0, 'Telefon', now(), ?) RETURNING id",
            [bin2hex(random_bytes(8)), bin2hex(random_bytes(8)), $this->getUser(self::EMAIL)->getId()],
        );
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
