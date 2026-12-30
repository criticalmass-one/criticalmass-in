<?php declare(strict_types=1);

namespace Tests\Controller\SocialNetwork;

use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Network;
use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Profile;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\Network\NetworkInterface;
use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Criticalmass\SocialNetwork\ProfileWriteException;
use App\Criticalmass\SocialNetwork\ProfileWriteRefusal;
use App\Criticalmass\SocialNetwork\ProfileWriter;
use App\Entity\City;
use App\Entity\SocialNetworkProfile;
use App\Repository\SocialNetworkProfileRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Tests\Controller\AbstractControllerTestCase;

/**
 * F10, Stand nach der Entscheidung vom 21.12.2026: Social-Media-Profile pflegt
 * jedes angemeldete Konto (anlegen, aendern, abschalten), neue Profile gehen sofort
 * an feeds. Gegen Missbrauch bleiben POST + CSRF, eine Drossel je Konto fuer neue
 * und fuer geaenderte Profile und die Pruefung der Adresse.
 */
class SocialNetworkProfileAbuseTest extends AbstractControllerTestCase
{
    private const string USER = 'testuser@criticalmass.in';
    private const string ADMIN = 'admin@criticalmass.in';

    /** @var list<string> */
    public static array $feedsCalls = [];

    public static bool $deleteFails = false;

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        self::$feedsCalls = [];
        self::$deleteFails = false;

        static::getContainer()->set(NetworkManagerInterface::class, new class implements NetworkManagerInterface {
            /** @return array<string, NetworkInterface> */
            public function getNetworkList(): array
            {
                return [
                    'twitter' => new Network(1, 'twitter', 'Twitter', 'fab fa-twitter', '#1da1f2', '#ffffff', '#^https?://(www\\.)?twitter\\.com/#'),
                    'homepage' => new Network(2, 'homepage', 'Homepage', 'far fa-globe', '#ffffff', '#000000', '#^https?://#'),
                    // Muster wie bei feeds (NetworkFixtures)
                    'mastodon' => new Network(3, 'mastodon', 'Mastodon', 'fab fa-mastodon', '#6364ff', '#ffffff', '#^(@?[A-Z0-9._%+\\-]+@[A-Z0-9.\\-]+\\.[A-Z]{2,}|https?://[A-Za-z0-9.\\-]+/@[A-Za-z0-9_]+/?$)#i'),
                    'bluesky_profile' => new Network(4, 'bluesky_profile', 'Bluesky', 'fab fa-bluesky', '#1185fe', '#ffffff', '#^(https?://bsky\\.app/profile/(did:plc:[a-z0-9]+|[a-z0-9.\\-]+\\.[a-z]{2,})/?|[a-z0-9.\\-]+\\.[a-z]{2,})$#i'),
                ];
            }

            public function hasNetwork(string $identifier): bool
            {
                return array_key_exists($identifier, $this->getNetworkList());
            }

            public function getNetwork(string $identifier): NetworkInterface
            {
                return $this->getNetworkList()[$identifier];
            }
        });

        static::getContainer()->set(FeedsApiClientInterface::class, new class implements FeedsApiClientInterface {
            public function getNetworks(): array
            {
                return [];
            }

            public function createProfile(string $identifier, string $networkIdentifier): Profile
            {
                SocialNetworkProfileAbuseTest::$feedsCalls[] = 'create:' . $identifier;

                return Profile::fromApiResponse(['id' => 777001, 'identifier' => $identifier]);
            }

            public function deleteProfile(int $feedsProfileId): void
            {
                SocialNetworkProfileAbuseTest::$feedsCalls[] = 'delete:' . $feedsProfileId;

                if (SocialNetworkProfileAbuseTest::$deleteFails) {
                    throw new \RuntimeException('feeds antwortet nicht');
                }
            }

            public function getProfile(int $feedsProfileId): ?Profile
            {
                return null;
            }

            public function getProfiles(?string $networkIdentifier = null): array
            {
                return [];
            }

            public function getTimelineItems(?int $limit = null, ?\DateTimeInterface $since = null, ?\DateTimeInterface $until = null, ?string $networkIdentifier = null, ?array $profileIds = null, string $orderDirection = 'desc'): array
            {
                return [];
            }

            public function getItems(?array $profileIds = null, int $page = 1, string $orderDirection = 'desc', ?\DateTimeInterface $since = null): array
            {
                return [];
            }
        });

        return $client;
    }

    /**
     * Ein gueltiges Token aus der Sitzung des Clients — so, wie es sich ein
     * angemeldetes Konto fuer jede ID selbst beschaffen kann.
     */
    private function csrfToken(KernelBrowser $client, string $id): string
    {
        $container = static::getContainer();
        $cookie = $client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($cookie);

        $session = $container->get('session.factory')->createSession();
        $session->setId($cookie->getValue());
        $session->start();

        $request = new Request();
        $request->setSession($session);
        $container->get('request_stack')->push($request);

        try {
            return $container->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $session->save();
            $container->get('request_stack')->pop();
        }
    }

    private function resetLimiters(string $email): void
    {
        foreach (['limiter.socialnetwork_add', 'limiter.socialnetwork_change'] as $id) {
            /** @var RateLimiterFactoryInterface $factory */
            $factory = static::getContainer()->get($id);
            $factory->create('user-' . $this->getUser($email)->getId())->reset();
        }
    }

    /**
     * Stellt das Fixture-Profil der Administration wieder her, das ein Test
     * geaendert oder abgeschaltet hat.
     */
    private function restoreAdminProfile(int $id): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        $profile = $em->getRepository(SocialNetworkProfile::class)->find($id);
        self::assertNotNull($profile);
        $profile
            ->setIdentifier('https://twitter.com/criticalmassHH')
            ->setNetwork('twitter')
            ->setEnabled(true)
            ->setFeedsProfileId(9001);
        $em->flush();
    }

    private function adminProfile(): SocialNetworkProfile
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        $profile = $em->getRepository(SocialNetworkProfile::class)->findOneBy(['identifier' => 'https://twitter.com/criticalmassHH']);
        self::assertNotNull($profile);
        self::assertSame('admin', $profile->getCreatedBy()?->getUsername());

        return $profile;
    }

    private function addProfile(KernelBrowser $client, string $identifier, ?string $network = 'twitter'): void
    {
        $crawler = $client->request('GET', '/hamburg/socialnetwork/add');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="social_network_profile_add"]')->form();
        $form['social_network_profile_add[identifier]'] = $identifier;

        if (null !== $network) {
            $form['social_network_profile_add[network]'] = $network;
        }

        $client->submit($form);
    }

    private function findByIdentifier(string $identifier): ?SocialNetworkProfile
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(SocialNetworkProfile::class)->findOneBy(['identifier' => $identifier]);
    }

    private function removeProfile(string $identifier): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        foreach ($em->getRepository(SocialNetworkProfile::class)->findBy(['identifier' => $identifier]) as $profile) {
            $em->remove($profile);
        }

        $em->flush();
    }

    public function testOtherAccountMayEditForeignProfile(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $profile = $this->adminProfile();
        $id = (int) $profile->getId();
        $changed = 'https://twitter.com/f10-fremd-' . bin2hex(random_bytes(3));

        try {
            $crawler = $client->request('GET', '/hamburg/socialnetwork/list');
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter(sprintf('a[href$="/socialnetwork/%d/edit"]', $id)));

            $crawler = $client->request('GET', sprintf('/socialnetwork/%d/edit', $id));
            self::assertResponseIsSuccessful();

            $form = $crawler->filter('form[name="social_network_profile_edit"]')->form();
            $form['social_network_profile_edit[identifier]'] = $changed;
            $client->submit($form);
            self::assertResponseRedirects();

            $profile = $this->findByIdentifier($changed);
            self::assertNotNull($profile);
            self::assertSame($id, $profile->getId());

            // Die neue Kennung wird sofort angemeldet, danach die alte bei feeds geloest.
            self::assertSame(['create:' . $changed, 'delete:9001'], self::$feedsCalls);
            self::assertSame(777001, $profile->getFeedsProfileId());
        } finally {
            $this->restoreAdminProfile($id);
        }
    }

    public function testUnchangedEditKeepsFeedsRegistration(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $id = (int) $this->adminProfile()->getId();

        $crawler = $client->request('GET', sprintf('/socialnetwork/%d/edit', $id));
        $client->submit($crawler->filter('form[name="social_network_profile_edit"]')->form());
        self::assertResponseRedirects();

        self::assertSame([], self::$feedsCalls);
        self::assertSame(9001, $this->adminProfile()->getFeedsProfileId());
    }

    public function testOtherAccountMayDisableForeignProfile(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $id = (int) $this->adminProfile()->getId();

        try {
            $crawler = $client->request('GET', '/hamburg/socialnetwork/list');
            self::assertResponseIsSuccessful();
            $client->submit($crawler->filter(sprintf('form[action$="/socialnetwork/%d/disable"]', $id))->form());
            self::assertResponseRedirects();

            $em = static::getContainer()->get('doctrine')->getManager();
            $em->clear();
            $profile = $em->getRepository(SocialNetworkProfile::class)->find($id);
            self::assertFalse($profile->isEnabled());
            self::assertNull($profile->getFeedsProfileId());
            self::assertSame(['delete:9001'], self::$feedsCalls);
        } finally {
            $this->restoreAdminProfile($id);
        }
    }

    public function testDisableWithoutCsrfTokenIsRejected(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $id = (int) $this->adminProfile()->getId();

        $client->request('POST', sprintf('/socialnetwork/%d/disable', $id), ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);

        // Per GET gibt es die Route nicht (nur POST).
        $client->request('GET', sprintf('/socialnetwork/%d/disable', $id));
        self::assertFalse($client->getResponse()->isSuccessful());
        self::assertFalse($client->getResponse()->isRedirection());

        self::assertTrue($this->adminProfile()->isEnabled());
        self::assertSame([], self::$feedsCalls);
    }

    public function testDisablingIsRateLimitedPerUser(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $id = (int) $this->adminProfile()->getId();

        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.socialnetwork_change');
        $limiter = $factory->create('user-' . $this->getUser(self::USER)->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        try {
            $client->request('GET', '/hamburg/socialnetwork/list');
            $token = $this->csrfToken($client, 'socialnetwork_disable_' . $id);

            $client->request('POST', sprintf('/socialnetwork/%d/disable', $id), ['_token' => $token]);
            self::assertResponseRedirects();

            self::assertTrue($this->adminProfile()->isEnabled());
            self::assertSame(9001, $this->adminProfile()->getFeedsProfileId());
            self::assertSame([], self::$feedsCalls);
        } finally {
            $this->resetLimiters(self::USER);
            $this->restoreAdminProfile($id);
        }
    }

    public function testEditingIsRateLimitedPerUser(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $id = (int) $this->adminProfile()->getId();

        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.socialnetwork_change');
        $limiter = $factory->create('user-' . $this->getUser(self::USER)->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        try {
            $crawler = $client->request('GET', sprintf('/socialnetwork/%d/edit', $id));
            $form = $crawler->filter('form[name="social_network_profile_edit"]')->form();
            $form['social_network_profile_edit[identifier]'] = 'https://twitter.com/f10-gedrosselt';
            $client->submit($form);
            self::assertResponseRedirects();

            self::assertSame('https://twitter.com/criticalmassHH', $this->adminProfile()->getIdentifier());
            self::assertSame([], self::$feedsCalls);
        } finally {
            $this->resetLimiters(self::USER);
            $this->restoreAdminProfile($id);
        }
    }

    public function testAdminMayEditForeignProfile(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::ADMIN);
        $profile = $this->adminProfile();

        $client->request('GET', sprintf('/socialnetwork/%d/edit', $profile->getId()));
        self::assertResponseIsSuccessful();
    }

    public function testProfileOfRegularUserIsRegisteredAtFeeds(): void
    {
        $identifier = 'https://twitter.com/f10-nutzer-' . bin2hex(random_bytes(3));
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);

        try {
            $this->addProfile($client, $identifier);
            self::assertResponseRedirects();

            $profile = $this->findByIdentifier($identifier);
            self::assertNotNull($profile);
            self::assertSame(self::USER, $profile->getCreatedBy()?->getEmail());
            self::assertSame(['create:' . $identifier], self::$feedsCalls);
            self::assertSame(777001, $profile->getFeedsProfileId());
        } finally {
            $this->removeProfile($identifier);
        }
    }

    public function testProfileOfAdminIsRegisteredAtFeeds(): void
    {
        $identifier = 'https://twitter.com/f10-admin-' . bin2hex(random_bytes(3));
        $client = $this->client();
        $this->loginAs($client, self::ADMIN);

        try {
            $this->addProfile($client, $identifier);
            self::assertResponseRedirects();

            self::assertSame(['create:' . $identifier], self::$feedsCalls);
            self::assertSame(777001, $this->findByIdentifier($identifier)?->getFeedsProfileId());
        } finally {
            $this->removeProfile($identifier);
        }
    }

    public function testAddressWithoutSchemeIsCompleted(): void
    {
        $handle = 'f10-ohne-schema-' . bin2hex(random_bytes(3));
        $identifier = 'https://twitter.com/' . $handle;
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);

        try {
            $this->addProfile($client, ' twitter.com/' . $handle . ' ');
            self::assertResponseRedirects();

            $profile = $this->findByIdentifier($identifier);
            self::assertNotNull($profile);
            self::assertSame('twitter', $profile->getNetwork());
            self::assertSame(['create:' . $identifier], self::$feedsCalls);
        } finally {
            $this->removeProfile($identifier);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidAddressProvider(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1/admin'];
        yield 'verkuerzte IPv4' => ['http://127.1/'];
        yield 'hexadezimale IPv4' => ['http://0x7f.1/'];
        yield 'IPv6' => ['http://[::1]/'];
        yield 'localhost' => ['http://localhost:8080/'];
        yield 'Name ohne Punkt' => ['http://intranet/'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'nur Handle' => ['@criticalmass'];
        yield 'Leerzeichen' => ['https://twitter.com/a b'];
    }

    #[DataProvider('invalidAddressProvider')]
    public function testInvalidAddressIsRejected(string $identifier): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);

        try {
            $this->addProfile($client, $identifier, 'homepage');
            self::assertResponseIsSuccessful();
            self::assertNull($this->findByIdentifier($identifier));
            self::assertSame([], self::$feedsCalls);
        } finally {
            $this->removeProfile($identifier);
        }
    }

    public function testInvalidAddressIsRejectedOnEdit(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $id = (int) $this->adminProfile()->getId();

        try {
            $crawler = $client->request('GET', sprintf('/socialnetwork/%d/edit', $id));
            $form = $crawler->filter('form[name="social_network_profile_edit"]')->form();
            $form['social_network_profile_edit[identifier]'] = 'http://169.254.169.254/latest/meta-data/';
            $client->submit($form);
            self::assertResponseIsSuccessful();

            self::assertSame('https://twitter.com/criticalmassHH', $this->adminProfile()->getIdentifier());
            self::assertSame([], self::$feedsCalls);
        } finally {
            $this->restoreAdminProfile($id);
        }
    }

    public function testAddingIsRateLimitedPerUser(): void
    {
        $identifier = 'https://twitter.com/f10-drossel-' . bin2hex(random_bytes(3));
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);

        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.socialnetwork_add');
        $limiter = $factory->create('user-' . $this->getUser(self::USER)->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        try {
            $this->addProfile($client, $identifier);
            self::assertResponseIsSuccessful();
            self::assertNull($this->findByIdentifier($identifier));
            self::assertSame([], self::$feedsCalls);
        } finally {
            $this->removeProfile($identifier);
            $this->resetLimiters(self::USER);
        }
    }

    /**
     * Legt neben dem Admin-Profil ein zweites Profil derselben Stadt mit
     * derselben Adresse an. feeds gibt fuer beide dieselbe ID zurueck.
     */
    private function duplicateOfAdminProfile(): SocialNetworkProfile
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        $profile = (new SocialNetworkProfile())
            ->setCity($em->getRepository(City::class)->findOneBy(['city' => 'Hamburg']))
            ->setCreatedBy($this->getUser(self::USER))
            ->setNetwork('twitter')
            ->setIdentifier('https://twitter.com/criticalmassHH')
            ->setEnabled(true)
            ->setFeedsProfileId(9001)
            ->setCreatedAt(new \DateTime());

        $em->persist($profile);
        $em->flush();

        return $profile;
    }

    private function removeProfileById(int $id): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        if (null !== $profile = $em->getRepository(SocialNetworkProfile::class)->find($id)) {
            $em->remove($profile);
            $em->flush();
        }
    }

    private function profileById(int $id): SocialNetworkProfile
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        $profile = $em->getRepository(SocialNetworkProfile::class)->find($id);
        self::assertNotNull($profile);

        return $profile;
    }

    private function changeLimiterRemaining(string $email): int
    {
        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.socialnetwork_change');

        return $factory->create('user-' . $this->getUser($email)->getId())->consume(0)->getRemainingTokens();
    }

    private function editIdentifier(KernelBrowser $client, int $id, string $identifier, ?string $network = null): void
    {
        $crawler = $client->request('GET', sprintf('/socialnetwork/%d/edit', $id));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="social_network_profile_edit"]')->form();
        $form['social_network_profile_edit[identifier]'] = $identifier;

        if (null !== $network) {
            $form['social_network_profile_edit[network]'] = $network;
        }

        $client->submit($form);
    }

    public function testEditingSharedFeedsProfileDoesNotDetachTheOtherProfile(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $adminId = (int) $this->adminProfile()->getId();
        $duplicateId = (int) $this->duplicateOfAdminProfile()->getId();
        $changed = 'https://twitter.com/f10-geteilt-' . bin2hex(random_bytes(3));

        try {
            $this->editIdentifier($client, $duplicateId, $changed);
            self::assertResponseRedirects();

            // Nur das neue Profil wird angemeldet; 9001 gehoert weiter Hamburg.
            self::assertSame(['create:' . $changed], self::$feedsCalls);
            self::assertSame(777001, $this->profileById($duplicateId)->getFeedsProfileId());
            self::assertSame(9001, $this->profileById($adminId)->getFeedsProfileId());
        } finally {
            $this->removeProfileById($duplicateId);
            $this->restoreAdminProfile($adminId);
        }
    }

    public function testFailedReleaseOfTheOldAddressIsKeptForALaterAttempt(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $adminId = (int) $this->adminProfile()->getId();
        self::$deleteFails = true;
        $keptId = null;

        try {
            $this->editIdentifier($client, $adminId, 'https://twitter.com/neu-' . bin2hex(random_bytes(3)));
            self::assertResponseRedirects();
            self::assertSame(777001, $this->profileById($adminId)->getFeedsProfileId());

            $kept = array_values(array_filter(
                static::getContainer()->get(SocialNetworkProfileRepository::class)->findDisabledWithFeedsProfileId(),
                static fn (SocialNetworkProfile $profile): bool => 9001 === $profile->getFeedsProfileId(),
            ));
            self::assertCount(1, $kept);
            $keptId = (int) $kept[0]->getId();
            self::assertSame('https://twitter.com/criticalmassHH', $kept[0]->getIdentifier());
            self::assertSame('Hamburg', $kept[0]->getCity()?->getCity());
        } finally {
            if (null !== $keptId) {
                $this->removeProfileById($keptId);
            }

            $this->restoreAdminProfile($adminId);
        }
    }

    public function testDisablingSharedFeedsProfileDoesNotDetachTheOtherProfile(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $adminId = (int) $this->adminProfile()->getId();
        $duplicateId = (int) $this->duplicateOfAdminProfile()->getId();

        try {
            $client->request('GET', '/hamburg/socialnetwork/list');
            $token = $this->csrfToken($client, 'socialnetwork_disable_' . $duplicateId);
            $client->request('POST', sprintf('/socialnetwork/%d/disable', $duplicateId), ['_token' => $token]);
            self::assertResponseRedirects();

            $duplicate = $this->profileById($duplicateId);
            self::assertFalse($duplicate->isEnabled());
            self::assertNull($duplicate->getFeedsProfileId());
            self::assertSame([], self::$feedsCalls);
            self::assertSame(9001, $this->profileById($adminId)->getFeedsProfileId());
        } finally {
            $this->removeProfileById($duplicateId);
            $this->restoreAdminProfile($adminId);
        }
    }

    public function testConcurrentEditIsRejectedWhileProfileIsLocked(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $id = (int) $this->adminProfile()->getId();

        /** @var LockFactory $lockFactory */
        $lockFactory = static::getContainer()->get('lock.factory');
        $lock = $lockFactory->createLock('socialnetwork_profile_' . $id);

        try {
            $crawler = $client->request('GET', sprintf('/socialnetwork/%d/edit', $id));
            $form = $crawler->filter('form[name="social_network_profile_edit"]')->form();
            $form['social_network_profile_edit[identifier]'] = 'https://twitter.com/f10-parallel';

            self::assertTrue($lock->acquire());
            $client->submit($form);
            self::assertResponseRedirects();

            self::assertSame('https://twitter.com/criticalmassHH', $this->adminProfile()->getIdentifier());
            self::assertSame(9001, $this->adminProfile()->getFeedsProfileId());
            self::assertSame([], self::$feedsCalls);

            $client->request('GET', '/hamburg/socialnetwork/list');
            $token = $this->csrfToken($client, 'socialnetwork_disable_' . $id);
            $client->request('POST', sprintf('/socialnetwork/%d/disable', $id), ['_token' => $token]);
            self::assertResponseRedirects();
            self::assertTrue($this->adminProfile()->isEnabled());
            self::assertSame([], self::$feedsCalls);
        } finally {
            $lock->release();
            $this->restoreAdminProfile($id);
        }
    }

    public function testBlueskyHandleIsKeptAndRegistered(): void
    {
        $identifier = 'f10-' . bin2hex(random_bytes(3)) . '.bsky.social';
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);

        try {
            $this->addProfile($client, $identifier, 'bluesky_profile');
            self::assertResponseRedirects();

            $profile = $this->findByIdentifier($identifier);
            self::assertNotNull($profile);
            self::assertSame('bluesky_profile', $profile->getNetwork());
            self::assertSame(['create:' . $identifier], self::$feedsCalls);
        } finally {
            $this->removeProfile($identifier);
        }
    }

    public function testMastodonHandleMayBeAddedAndEdited(): void
    {
        $identifier = '@f10' . bin2hex(random_bytes(3)) . '@mastodon.social';
        $changed = '@f10' . bin2hex(random_bytes(3)) . '@chaos.social';
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);

        try {
            $this->addProfile($client, $identifier, 'mastodon');
            self::assertResponseRedirects();

            $profile = $this->findByIdentifier($identifier);
            self::assertNotNull($profile);
            self::assertSame('mastodon', $profile->getNetwork());

            $this->editIdentifier($client, (int) $profile->getId(), $changed);
            self::assertResponseRedirects();

            self::assertNotNull($this->findByIdentifier($changed));
            // Der gemockte Client vergibt immer die ID 777001; alte und neue ID
            // sind hier gleich, deshalb wird nichts geloest.
            self::assertSame(['create:' . $identifier, 'create:' . $changed], self::$feedsCalls);
        } finally {
            $this->removeProfile($identifier);
            $this->removeProfile($changed);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function legacyIdentifierProvider(): iterable
    {
        yield 'Bluesky-Handle' => ['alice.bsky.social', 'bluesky_profile'];
        yield 'ohne Schema' => ['www.example.de', 'homepage'];
        yield 'Leerzeichen' => [' https://twitter.com/criticalmassHH ', 'twitter'];
    }

    /**
     * Ein Bestandsprofil, das die heutige Regel nicht erfuellt oder anders
     * geschrieben ist, bleibt beim Speichern ohne Aenderung, wie es ist.
     */
    #[DataProvider('legacyIdentifierProvider')]
    public function testUnchangedSaveOfLegacyProfileKeepsFeedsRegistration(string $identifier, string $network): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $id = (int) $this->adminProfile()->getId();

        $em = static::getContainer()->get('doctrine')->getManager();
        $em->getRepository(SocialNetworkProfile::class)->find($id)->setIdentifier($identifier)->setNetwork($network);
        $em->flush();

        try {
            $crawler = $client->request('GET', sprintf('/socialnetwork/%d/edit', $id));
            $client->submit($crawler->filter('form[name="social_network_profile_edit"]')->form());
            self::assertResponseRedirects();

            $profile = $this->profileById($id);
            self::assertSame($identifier, $profile->getIdentifier());
            self::assertSame(9001, $profile->getFeedsProfileId());
            self::assertSame([], self::$feedsCalls);
        } finally {
            $this->restoreAdminProfile($id);
        }
    }

    public function testUnchangedSaveDoesNotCountAgainstTheThrottle(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);
        $id = (int) $this->adminProfile()->getId();
        $before = $this->changeLimiterRemaining(self::USER);

        $crawler = $client->request('GET', sprintf('/socialnetwork/%d/edit', $id));
        $client->submit($crawler->filter('form[name="social_network_profile_edit"]')->form());
        self::assertResponseRedirects();

        self::assertSame($before, $this->changeLimiterRemaining(self::USER));
    }

    public function testAdminIsNotThrottled(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::ADMIN);
        $this->resetLimiters(self::ADMIN);
        $id = (int) $this->adminProfile()->getId();
        $changed = 'https://twitter.com/f10-admin-ohne-drossel';

        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.socialnetwork_change');
        $limiter = $factory->create('user-' . $this->getUser(self::ADMIN)->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        try {
            $this->editIdentifier($client, $id, $changed);
            self::assertResponseRedirects();
            self::assertSame($changed, $this->profileById($id)->getIdentifier());

            $client->request('GET', '/hamburg/socialnetwork/list');
            $token = $this->csrfToken($client, 'socialnetwork_disable_' . $id);
            $client->request('POST', sprintf('/socialnetwork/%d/disable', $id), ['_token' => $token]);
            self::assertResponseRedirects();
            self::assertFalse($this->profileById($id)->isEnabled());
        } finally {
            $this->resetLimiters(self::ADMIN);
            $this->restoreAdminProfile($id);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ordinaryAddressProvider(): iterable
    {
        yield 'Facebook profile.php' => ['https://www.facebook.com/profile.php?id=100064123456789', 'https://www.facebook.com/profile.php?id=100064123456789'];
        yield 'Instagram mit Query' => ['https://www.instagram.com/criticalmass_f10/?hl=de', 'https://www.instagram.com/criticalmass_f10/?hl=de'];
        yield 'www ohne Schema' => ['www.instagram.com/criticalmass_f10x', 'https://www.instagram.com/criticalmass_f10x'];
        yield 'Umlautdomain' => ['https://münster-f10.de/', 'https://münster-f10.de/'];
        yield 'Port' => ['https://example-f10.de:8443/termine', 'https://example-f10.de:8443/termine'];
    }

    #[DataProvider('ordinaryAddressProvider')]
    public function testOrdinaryAddressIsAccepted(string $input, string $stored): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetLimiters(self::USER);

        try {
            $this->addProfile($client, $input, 'homepage');
            self::assertResponseRedirects();
            self::assertNotNull($this->findByIdentifier($stored));
            self::assertSame(['create:' . $stored], self::$feedsCalls);
        } finally {
            $this->removeProfile($stored);
        }
    }

    /** Das Profil eines Kontos aendert nur dieses selbst oder die Administration. */
    public function testTheProfileOfAnAccountIsNotEditedByOthers(): void
    {
        $client = $this->client();
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->getConnection()->beginTransaction();

        try {
            $own = (new SocialNetworkProfile())
                ->setUser($this->getUser(self::ADMIN))
                ->setNetwork('homepage')
                ->setIdentifier('https://konto.example/')
                ->setCreatedAt(new \DateTime())
                ->setFeedsProfileId(9103);
            $em->persist($own);
            $em->flush();
            $id = (int) $own->getId();

            $this->loginAs($client, self::USER);
            $this->resetLimiters(self::USER);
            $client->request('GET', '/hamburg/socialnetwork/list');
            $token = $this->csrfToken($client, 'socialnetwork_disable_' . $id);

            $client->request('GET', sprintf('/socialnetwork/%d/edit', $id));
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', sprintf('/socialnetwork/%d/edit', $id));
            self::assertResponseStatusCodeSame(403);
            $client->request('POST', sprintf('/socialnetwork/%d/disable', $id), ['_token' => $token]);
            self::assertResponseStatusCodeSame(403);

            // Dieselbe Regel gilt fuer jeden Schreibweg, auch API und MCP.
            $writer = static::getContainer()->get(ProfileWriter::class);
            $profile = $em->find(SocialNetworkProfile::class, $id);
            self::assertNotNull($profile);

            foreach ([
                fn () => $writer->update($profile, $this->getUser(self::USER), static fn () => self::fail('Es wird nichts geaendert.')),
                fn () => $writer->disable($profile, $this->getUser(self::USER)),
            ] as $write) {
                try {
                    $write();
                    self::fail('Die Aenderung wird abgelehnt.');
                } catch (ProfileWriteException $exception) {
                    self::assertSame(ProfileWriteRefusal::Foreign, $exception->refusal);
                }
            }

            self::assertTrue($profile->isEnabled());
            self::assertSame([], self::$feedsCalls);
            self::assertTrue($writer->mayChange($profile, $this->getUser(self::ADMIN)));
            self::assertTrue($writer->mayChange($profile, null), 'Eigene Dienste');
            $profile->setUser($this->getUser(self::USER));
            self::assertTrue($writer->mayChange($profile, $this->getUser(self::USER)));
        } finally {
            $em->getConnection()->rollBack();
        }
    }
}
