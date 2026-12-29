<?php declare(strict_types=1);

namespace Tests\Command\Ride;

use App\Command\Ride\ClearDisabledRideRoutesCommand;
use App\Repository\RideRouteRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class ClearDisabledRideRoutesCommandTest extends TestCase
{
    public function testDryRunOnlyCounts(): void
    {
        $repository = $this->createMock(RideRouteRepository::class);
        $repository->expects($this->once())->method('countCoursesDisabledBefore')->willReturn(3);
        $repository->expects($this->never())->method('clearCoursesDisabledBefore');

        $tester = new CommandTester(new ClearDisabledRideRoutesCommand($repository));

        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('Would clear 3 ride route(s)', $tester->getDisplay());
    }

    public function testClearsCoursesThirtyDaysAfterTheyWereDisabled(): void
    {
        $repository = $this->createMock(RideRouteRepository::class);
        $repository
            ->expects($this->once())
            ->method('clearCoursesDisabledBefore')
            ->with(self::callback(static fn (\DateTime $before): bool => abs($before->getTimestamp() - (time() - 30 * 86400)) <= 3700))
            ->willReturn(2);

        $tester = new CommandTester(new ClearDisabledRideRoutesCommand($repository));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Cleared 2 ride route(s)', $tester->getDisplay());
    }
}
