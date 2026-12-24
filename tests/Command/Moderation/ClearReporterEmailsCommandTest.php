<?php declare(strict_types=1);

namespace Tests\Command\Moderation;

use App\Command\Moderation\ClearReporterEmailsCommand;
use App\Repository\PostReportRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class ClearReporterEmailsCommandTest extends TestCase
{
    public function testDryRunOnlyCounts(): void
    {
        $repository = $this->createMock(PostReportRepository::class);
        $repository->expects($this->once())->method('countReporterEmailsDecidedBefore')->willReturn(3);
        $repository->expects($this->never())->method('clearReporterEmailsDecidedBefore');

        $tester = new CommandTester(new ClearReporterEmailsCommand($repository));

        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('Would clear 3 email address(es)', $tester->getDisplay());
    }

    public function testClearsAddressesThirtyDaysAfterTheDecision(): void
    {
        $repository = $this->createMock(PostReportRepository::class);
        $repository
            ->expects($this->once())
            ->method('clearReporterEmailsDecidedBefore')
            ->with(self::callback(static fn (\DateTime $before): bool => abs($before->getTimestamp() - (time() - 30 * 86400)) <= 3700))
            ->willReturn(2);

        $tester = new CommandTester(new ClearReporterEmailsCommand($repository));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Cleared 2 email address(es)', $tester->getDisplay());
    }
}
