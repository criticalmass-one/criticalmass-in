<?php declare(strict_types=1);

namespace Tests\Command\SocialNetwork;

use App\Command\SocialNetwork\MigrateToFeedsCommand;
use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Profile;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Entity\City;
use App\Entity\SocialNetworkProfile;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Seit dem 21.12.2026 (F10 teilweise zurueckgenommen) gibt es keine Freigabe mehr:
 * Der Sammellauf meldet jedes aktive Profil ohne Feeds-ID bei feeds an, egal wer
 * es angelegt hat. Er holt so die Anmeldungen nach, die beim Anlegen scheiterten.
 */
class MigrateToFeedsCommandTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    /** @var list<string> */
    private array $feedsCalls = [];

    /** @var list<int> */
    private array $createdIds = [];

    /** @var list<int> Fixture-Profile ohne Feeds-ID, die der echte Lauf mit anmeldet */
    private array $unregisteredFixtureIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
        $this->feedsCalls = [];
        $this->createdIds = [];
        $this->unregisteredFixtureIds = array_map(
            static fn (SocialNetworkProfile $profile): int => (int) $profile->getId(),
            $this->entityManager->getRepository(SocialNetworkProfile::class)->findBy(['feedsProfileId' => null]),
        );
    }

    protected function tearDown(): void
    {
        $this->entityManager->clear();

        foreach ($this->createdIds as $id) {
            $profile = $this->entityManager->find(SocialNetworkProfile::class, $id);

            if (null !== $profile) {
                $this->entityManager->remove($profile);
            }
        }

        foreach ($this->unregisteredFixtureIds as $id) {
            $this->entityManager->find(SocialNetworkProfile::class, $id)?->setFeedsProfileId(null);
        }

        $this->entityManager->flush();

        parent::tearDown();
    }

    private function profile(string $email, string $suffix, ?string $identifier = null, string $network = 'twitter'): SocialNetworkProfile
    {
        $city = $this->entityManager->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($city);
        self::assertNotNull($user);

        $profile = new SocialNetworkProfile();
        $profile
            ->setCity($city)
            ->setIdentifier($identifier ?? 'https://twitter.com/f10-migrate-' . $suffix . '-' . bin2hex(random_bytes(3)))
            ->setNetwork($network)
            ->setEnabled(true)
            ->setCreatedBy($user)
            ->setCreatedAt(new \DateTime());

        $this->entityManager->persist($profile);
        $this->entityManager->flush();
        $this->createdIds[] = (int) $profile->getId();

        return $profile;
    }

    private function tester(): CommandTester
    {
        $test = $this;

        $client = new class($test) implements FeedsApiClientInterface {
            public function __construct(private readonly MigrateToFeedsCommandTest $test)
            {
            }

            public function getNetworks(): array
            {
                return [];
            }

            public function createProfile(string $identifier, string $networkIdentifier): Profile
            {
                $this->test->recordFeedsCall('create:' . $identifier);

                return Profile::fromApiResponse(['id' => 778001, 'identifier' => $identifier]);
            }

            public function deleteProfile(int $feedsProfileId): void
            {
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
        };

        return new CommandTester(new MigrateToFeedsCommand($this->entityManager, $client));
    }

    public function recordFeedsCall(string $call): void
    {
        $this->feedsCalls[] = $call;
    }

    private function feedsProfileId(int $id): ?int
    {
        $this->entityManager->clear();

        return $this->entityManager->find(SocialNetworkProfile::class, $id)?->getFeedsProfileId();
    }

    public function testBulkRunRegistersProfilesOfRegularAccounts(): void
    {
        $userProfile = $this->profile('testuser@criticalmass.in', 'nutzer');
        $adminProfile = $this->profile('admin@criticalmass.in', 'admin');

        $tester = $this->tester();
        $tester->execute(['--dry-run' => true], ['interactive' => false]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());

        self::assertStringContainsString(sprintf('Would create feeds profile for #%d:', $adminProfile->getId()), $display);
        self::assertStringContainsString(sprintf('Would create feeds profile for #%d:', $userProfile->getId()), $display);
        self::assertStringNotContainsString('approval', $display);
        self::assertSame([], $this->feedsCalls);

        $tester->execute([], ['interactive' => false]);

        self::assertContains('create:' . $userProfile->getIdentifier(), $this->feedsCalls);
        self::assertContains('create:' . $adminProfile->getIdentifier(), $this->feedsCalls);
        self::assertSame(778001, $this->feedsProfileId((int) $userProfile->getId()));
        self::assertSame(778001, $this->feedsProfileId((int) $adminProfile->getId()));
    }

    public function testApprovalOptionIsGone(): void
    {
        $this->expectException(\Symfony\Component\Console\Exception\InvalidOptionException::class);

        $this->tester()->execute(['--id' => ['1']], ['interactive' => false]);
    }

    /**
     * Profile aus API/MCP oder aus der Zeit vor der Adresspruefung kommen hier
     * ungeprueft an; was die Regel des Webformulars nicht besteht, geht nicht
     * an feeds.
     */
    public function testBulkRunSkipsUnacceptableAddresses(): void
    {
        $internal = $this->profile('testuser@criticalmass.in', 'intern', 'http://169.254.169.254/latest/meta-data/', 'homepage');
        $handle = $this->profile('testuser@criticalmass.in', 'mastodon', '@f10' . bin2hex(random_bytes(3)) . '@mastodon.social', 'mastodon');

        $tester = $this->tester();
        $tester->execute([], ['interactive' => false]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());

        self::assertNotContains('create:' . $internal->getIdentifier(), $this->feedsCalls);
        self::assertNull($this->feedsProfileId((int) $internal->getId()));
        self::assertStringContainsString(sprintf('Profile #%d', $internal->getId()), $display);
        self::assertStringContainsString('Rejected (address not acceptable): ', $display);

        self::assertContains('create:' . $handle->getIdentifier(), $this->feedsCalls);
    }
}
