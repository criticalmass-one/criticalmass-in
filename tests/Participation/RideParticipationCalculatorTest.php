<?php declare(strict_types=1);

namespace Tests\Participation;

use App\Criticalmass\Participation\Calculator\RideParticipationCalculator;
use App\Entity\Participation;
use App\Entity\Ride;
use App\Repository\ParticipationRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RideParticipationCalculatorTest extends TestCase
{
    #[Test]
    public function countsPerStatusOnlyWhileTheRideIsLocked(): void
    {
        $ride = new Ride();

        $locked = false;

        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects(self::once())->method('lock')->with($ride, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(static function () use (&$locked): void {
                $locked = true;
            });

        $repository = $this->createMock(ParticipationRepository::class);
        $repository->method('countParticipationsForRide')->willReturnCallback(
            static function (Ride $r, string $status) use (&$locked): int {
                self::assertTrue($locked);

                return match ($status) {
                    'yes' => 12,
                    'maybe' => 3,
                    'no' => 1,
                    default => throw new \LogicException('unexpected status ' . $status),
                };
            }
        );

        $query = $this->createMock(Query::class);
        $query->expects(self::once())->method('execute')->with(['yes' => 12, 'maybe' => 3, 'no' => 1, 'ride' => $ride]);

        $manager->expects(self::once())->method('wrapInTransaction')->willReturnCallback(static fn (callable $function): mixed => $function($manager));
        $manager->method('createQuery')->willReturn($query);

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getRepository')->with(Participation::class)->willReturn($repository);
        $registry->method('getManager')->willReturn($manager);

        $calculator = (new RideParticipationCalculator($registry))->setRide($ride);

        self::assertSame($calculator, $calculator->calculate());
        self::assertSame(12, $ride->getParticipationsNumberYes());
        self::assertSame(3, $ride->getParticipationsNumberMaybe());
        self::assertSame(1, $ride->getParticipationsNumberNo());
    }
}
