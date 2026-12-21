<?php declare(strict_types=1);

namespace Tests\Controller\SocialNetwork;

use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Network;
use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Profile;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\Network\NetworkInterface;
use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Entity\SocialNetworkProfile;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Tests\Controller\AbstractControllerTestCase;

/**
 * F10: Jedes Konto legte Profile an, die sofort bezahlte Abrufe bei feeds
 * ausloesten, und konnte fremde Profile aendern oder abschalten.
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

    private function resetAddLimiter(string $email): void
    {
        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.socialnetwork_add');
        $factory->create('user-' . $this->getUser($email)->getId())->reset();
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

    private function addProfile(KernelBrowser $client, string $identifier): void
    {
        $crawler = $client->request('GET', '/hamburg/socialnetwork/add');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="social_network_profile_add"]')->form();
        $form['social_network_profile_add[identifier]'] = $identifier;
        $form['social_network_profile_add[network]'] = 'twitter';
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

    public function testForeignProfileCannotBeEdited(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $profile = $this->adminProfile();

        $client->request('GET', sprintf('/socialnetwork/%d/edit', $profile->getId()));
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', sprintf('/socialnetwork/%d/edit', $profile->getId()), [
            'social_network_profile_edit' => ['identifier' => 'https://example.org/umgebogen', 'network' => 'homepage'],
        ]);
        self::assertResponseStatusCodeSame(403);

        self::assertSame('https://twitter.com/criticalmassHH', $this->adminProfile()->getIdentifier());
    }

    public function testForeignProfileCannotBeDisabled(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $profile = $this->adminProfile();

        // Das Token bekommt jedes Konto aus der eigenen Sitzung — es schuetzt nicht vor Absicht.
        $client->request('GET', '/hamburg/socialnetwork/list');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $client->getCrawler()->filter(sprintf('form[action$="/socialnetwork/%d/disable"]', $profile->getId())));
        $token = $this->csrfToken($client, 'socialnetwork_disable_' . $profile->getId());

        $client->request('POST', sprintf('/socialnetwork/%d/disable', $profile->getId()), ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);

        $profile = $this->adminProfile();
        self::assertTrue($profile->isEnabled());
        self::assertSame(9001, $profile->getFeedsProfileId());
        self::assertSame([], self::$feedsCalls);
    }

    public function testAdminMayEditForeignProfile(): void
    {
        $client = $this->client();
        $this->loginAs($client, self::ADMIN);
        $profile = $this->adminProfile();

        $client->request('GET', sprintf('/socialnetwork/%d/edit', $profile->getId()));
        self::assertResponseIsSuccessful();
    }

    public function testProfileOfRegularUserIsNotRegisteredAtFeeds(): void
    {
        $identifier = 'https://twitter.com/f10-nutzer-' . bin2hex(random_bytes(3));
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetAddLimiter(self::USER);

        try {
            $this->addProfile($client, $identifier);
            self::assertResponseRedirects();

            $profile = $this->findByIdentifier($identifier);
            self::assertNotNull($profile, 'Das Profil wird weiterhin angelegt.');
            self::assertNull($profile->getFeedsProfileId());
            self::assertSame([], self::$feedsCalls, 'Ohne Freigabe darf kein Abruf bei feeds entstehen.');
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

    public function testCreatorMayDisableOwnProfile(): void
    {
        $identifier = 'https://twitter.com/f10-eigen-' . bin2hex(random_bytes(3));
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetAddLimiter(self::USER);

        try {
            $this->addProfile($client, $identifier);
            $profile = $this->findByIdentifier($identifier);
            self::assertNotNull($profile);

            $crawler = $client->request('GET', '/hamburg/socialnetwork/list');
            $client->submit($crawler->filter(sprintf('form[action$="/socialnetwork/%d/disable"]', $profile->getId()))->form());
            self::assertResponseRedirects();

            self::assertFalse($this->findByIdentifier($identifier)?->isEnabled());
        } finally {
            $this->removeProfile($identifier);
        }
    }

    /**
     * Die Freigabe fuer feeds gilt einer Kennung. Biegt der Ersteller sie danach um,
     * muss das Profil bei feeds geloest werden, sonst wird die neue Kennung nie geprueft.
     */
    public function testChangingIdentifierOfApprovedProfileWithdrawsFeedsRegistration(): void
    {
        $identifier = 'https://twitter.com/f10-umbiegen-' . bin2hex(random_bytes(3));
        $changed = $identifier . '-neu';
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetAddLimiter(self::USER);

        try {
            $this->addProfile($client, $identifier);
            $profile = $this->findByIdentifier($identifier);
            self::assertNotNull($profile);

            // Freigegeben, wie es migrate-to-feeds --id getan haette.
            $em = static::getContainer()->get('doctrine')->getManager();
            $em->getRepository(SocialNetworkProfile::class)->find($profile->getId())->setFeedsProfileId(4242);
            $em->flush();

            // Ohne Aenderung bleibt die Freigabe.
            $crawler = $client->request('GET', sprintf('/socialnetwork/%d/edit', $profile->getId()));
            self::assertResponseIsSuccessful();
            $client->submit($crawler->filter('form[name="social_network_profile_edit"]')->form());
            self::assertResponseRedirects();
            self::assertSame(4242, $this->findByIdentifier($identifier)?->getFeedsProfileId());
            self::assertSame([], self::$feedsCalls);

            $crawler = $client->request('GET', sprintf('/socialnetwork/%d/edit', $profile->getId()));
            $form = $crawler->filter('form[name="social_network_profile_edit"]')->form();
            $form['social_network_profile_edit[identifier]'] = $changed;
            $client->submit($form);
            self::assertResponseRedirects();

            $profile = $this->findByIdentifier($changed);
            self::assertNotNull($profile);
            self::assertNull($profile->getFeedsProfileId());
            self::assertSame(['delete:4242'], self::$feedsCalls);
        } finally {
            $this->removeProfile($identifier);
            $this->removeProfile($changed);
        }
    }

    public function testAddingIsRateLimitedPerUser(): void
    {
        $identifier = 'https://twitter.com/f10-drossel-' . bin2hex(random_bytes(3));
        $client = $this->client();
        $this->loginAs($client, self::USER);
        $this->resetAddLimiter(self::USER);

        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.socialnetwork_add');
        $limiter = $factory->create('user-' . $this->getUser(self::USER)->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        try {
            $this->addProfile($client, $identifier);
            self::assertResponseIsSuccessful();
            self::assertNull($this->findByIdentifier($identifier));
        } finally {
            $this->removeProfile($identifier);
            $this->resetAddLimiter(self::USER);
        }
    }
}
