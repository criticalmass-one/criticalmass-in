<?php declare(strict_types=1);

namespace Tests\Command\SocialNetwork;

use App\Command\SocialNetwork\ReleaseFromFeedsCommand;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsProfileReleaser;
use App\Entity\City;
use App\Entity\SocialNetworkProfile;
use App\Repository\SocialNetworkProfileRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ReleaseFromFeedsCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private SocialNetworkProfile $profile;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->getConnection()->beginTransaction();

        $this->profile = (new SocialNetworkProfile())
            ->setCity($this->em->getRepository(City::class)->findOneBy(['city' => 'Hamburg']))
            ->setIdentifier('https://example.org/abgeschaltet')
            ->setNetwork('homepage')
            ->setEnabled(false)
            ->setFeedsProfileId(778123)
            ->setCreatedAt(new \DateTime());
        $this->em->persist($this->profile);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();

        parent::tearDown();
    }

    private function tester(FeedsApiClientInterface $client): CommandTester
    {
        $repository = $this->em->getRepository(SocialNetworkProfile::class);
        self::assertInstanceOf(SocialNetworkProfileRepository::class, $repository);

        return new CommandTester(new ReleaseFromFeedsCommand($this->em, $repository, new FeedsProfileReleaser($client, $repository, new NullLogger())));
    }

    public function testReleasesWhatIsStillLinked(): void
    {
        $client = $this->createMock(FeedsApiClientInterface::class);
        $client->expects(self::once())->method('deleteProfile')->with(778123);

        self::assertSame(Command::SUCCESS, $this->tester($client)->execute([]));

        $this->em->refresh($this->profile);
        self::assertNull($this->profile->getFeedsProfileId());
        self::assertFalse($this->profile->isEnabled());
    }

    public function testKeepsTheFeedsIdWhileFeedsIsDown(): void
    {
        $client = $this->createStub(FeedsApiClientInterface::class);
        $client->method('deleteProfile')->willThrowException(new \RuntimeException('down'));

        self::assertSame(Command::FAILURE, $this->tester($client)->execute([]));

        $this->em->refresh($this->profile);
        self::assertSame(778123, $this->profile->getFeedsProfileId());
    }

    public function testDryRunAsksNobody(): void
    {
        $client = $this->createMock(FeedsApiClientInterface::class);
        $client->expects(self::never())->method('deleteProfile');

        $tester = $this->tester($client);
        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('778123', $tester->getDisplay());
    }
}
