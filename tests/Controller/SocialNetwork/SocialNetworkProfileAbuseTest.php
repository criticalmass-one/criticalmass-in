<?php declare(strict_types=1);

namespace Tests\Controller\SocialNetwork;

use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Network;
use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Profile;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\Network\NetworkInterface;
use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Entity\SocialNetworkProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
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

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        self::$feedsCalls = [];

        static::getContainer()->set(NetworkManagerInterface::class, new class implements NetworkManagerInterface {
            /** @return array<string, NetworkInterface> */
            public function getNetworkList(): array
            {
                return [
                    'twitter' => new Network(1, 'twitter', 'Twitter', 'fab fa-twitter', '#1da1f2', '#ffffff', '#^https?://(www\\.)?twitter\\.com/#'),
                    'homepage' => new Network(2, 'homepage', 'Homepage', 'far fa-globe', '#ffffff', '#000000', '#^https?://#'),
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

            public function getItems(?array $profileIds = null, int $page = 1, string $orderDirection = 'desc'): array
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

            // Die alte Kennung wird bei feeds geloest, die neue sofort angemeldet.
            self::assertSame(['delete:9001', 'create:' . $changed], self::$feedsCalls);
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
}
