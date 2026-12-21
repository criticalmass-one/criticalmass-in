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
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * F10: Der Sammellauf von migrate-to-feeds gehoert zum Anlegen jeder neuen Stadt.
 * Er darf Profile gewoehnlicher Konten nicht ungeprueft bei feeds anmelden; die
 * brauchen eine Einzelfreigabe per --id mit Bestaetigung.
 */
class MigrateToFeedsCommandTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    /** @var list<string> */
    private array $feedsCalls = [];

    /** @var list<int> */
    private array $createdIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
        $this->feedsCalls = [];
        $this->createdIds = [];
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

        $this->entityManager->flush();

        parent::tearDown();
    }

    private function profile(string $email, string $suffix): SocialNetworkProfile
    {
        $city = $this->entityManager->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($city);
        self::assertNotNull($user);

        $profile = new SocialNetworkProfile();
        $profile
            ->setCity($city)
            ->setIdentifier('https://twitter.com/f10-migrate-' . $suffix . '-' . bin2hex(random_bytes(3)))
            ->setNetwork('twitter')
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

            public function getItems(?array $profileIds = null, int $page = 1, string $orderDirection = 'desc'): array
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

    public function testBulkRunSkipsProfilesOfRegularAccounts(): void
    {
        $userProfile = $this->profile('testuser@criticalmass.in', 'nutzer');
        $adminProfile = $this->profile('admin@criticalmass.in', 'admin');

        $tester = $this->tester();
        $tester->execute(['--dry-run' => true], ['interactive' => false]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());

        self::assertStringContainsString(sprintf('Would create feeds profile for #%d:', $adminProfile->getId()), $display);
        self::assertStringNotContainsString(sprintf('Would create feeds profile for #%d:', $userProfile->getId()), $display);
        self::assertStringContainsString(sprintf('--id=%d', $userProfile->getId()), $display);

        // Echter Lauf, beschraenkt auf die beiden Profile, aber ohne Freigabe des
        // Nutzerprofils: --id ohne Bestaetigung (nicht interaktiv) gilt als nein.
        $tester->execute(['--id' => [(string) $adminProfile->getId(), (string) $userProfile->getId()]], ['interactive' => false]);

        self::assertSame(['create:' . $adminProfile->getIdentifier()], $this->feedsCalls);
        self::assertSame(778001, $this->feedsProfileId((int) $adminProfile->getId()));
        self::assertNull($this->feedsProfileId((int) $userProfile->getId()));
    }

    public function testExplicitApprovalWithConfirmationRegistersProfile(): void
    {
        $userProfile = $this->profile('testuser@criticalmass.in', 'freigabe');

        $tester = $this->tester();
        $tester->setInputs(['no']);
        $tester->execute(['--id' => [(string) $userProfile->getId()]]);
        self::assertSame([], $this->feedsCalls);
        self::assertNull($this->feedsProfileId((int) $userProfile->getId()));

        $tester->setInputs(['yes']);
        $tester->execute(['--id' => [(string) $userProfile->getId()]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(['create:' . $userProfile->getIdentifier()], $this->feedsCalls);
        self::assertSame(778001, $this->feedsProfileId((int) $userProfile->getId()));
    }

    public function testInvalidIdIsRejected(): void
    {
        $tester = $this->tester();
        $tester->execute(['--id' => ['12;drop']], ['interactive' => false]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame([], $this->feedsCalls);
    }
}
