<?php declare(strict_types=1);

namespace Tests\Repository;

use App\Entity\Post;
use App\Entity\PostReport;
use App\Entity\Ride;
use App\Entity\User;
use App\Enum\PostReportReasonEnum;
use App\Enum\PostReportStatusEnum;
use App\Repository\PostReportRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class PostReportRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em = static::getContainer()->get('doctrine')->getManager();
    }

    private function createReport(?string $decidedAt): PostReport
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'admin@criticalmass.in']);
        self::assertNotNull($user);

        $post = (new Post())
            ->setRide($this->em->getRepository(Ride::class)->findOneBy([]))
            ->setUser($user)
            ->setText('Gemeldeter Testbeitrag ' . uniqid());

        $report = (new PostReport($post))
            ->setReporterEmail('gast@example.org')
            ->setReason(PostReportReasonEnum::SPAM);

        if (null !== $decidedAt) {
            $report->decide(PostReportStatusEnum::DISMISSED, $user, 'Notiz');
            $report->getDecidedAt()?->modify($decidedAt);
        }

        $this->em->persist($post);
        $this->em->persist($report);
        $this->em->flush();

        return $report;
    }

    public function testClearsOnlyAddressesOfReportsDecidedBeforeTheDate(): void
    {
        $old = $this->createReport('-31 days')->getId();
        $recent = $this->createReport('-29 days')->getId();
        $open = $this->createReport(null)->getId();

        /** @var PostReportRepository $repository */
        $repository = $this->em->getRepository(PostReport::class);
        $decidedBefore = new \DateTime('-30 days');

        $count = $repository->countReporterEmailsDecidedBefore($decidedBefore);
        self::assertGreaterThanOrEqual(1, $count);
        self::assertSame($count, $repository->clearReporterEmailsDecidedBefore($decidedBefore));
        self::assertSame(0, $repository->countReporterEmailsDecidedBefore($decidedBefore));

        $this->em->clear();

        $cleared = $repository->find($old);
        self::assertNull($cleared?->getReporterEmail());
        self::assertSame('Notiz', $cleared?->getDecisionNote(), 'Die Meldung selbst bleibt.');
        self::assertSame('gast@example.org', $repository->find($recent)?->getReporterEmail());
        self::assertSame('gast@example.org', $repository->find($open)?->getReporterEmail());
    }
}
