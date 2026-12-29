<?php declare(strict_types=1);

namespace Tests\Criticalmass\RideRoute;

use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Criticalmass\PlannedRoute\PlannedRouteImportException;
use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Criticalmass\RideRoute\RideRouteException;
use App\Criticalmass\RideRoute\RideRouteManager;
use App\Entity\PlannedRoute;
use App\Entity\Ride;
use App\Entity\RideRoute;
use App\Entity\User;
use App\Repository\RideRouteRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\EntityIdHelper;

/**
 * Ohne Datenbank: Besitzprüfung, Grenzen und das, was beim Ersetzen mit der alten Zeile
 * geschieht. Dass Sperre und Transaktion gegen PostgreSQL halten, prüft der Controller-Test.
 */
class RideRouteManagerTest extends TestCase
{
    public function testAForeignPlannedRouteIsRefusedBeforeAnythingIsWritten(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('wrapInTransaction');
        $entityManager->expects($this->never())->method('persist');
        $entityManager->expects($this->never())->method('flush');

        $manager = new RideRouteManager($entityManager, $this->createStub(RideRouteRepository::class), $this->createStub(PlannedRouteImporter::class));

        $this->expectException(RideRouteException::class);
        $this->expectExceptionMessage(RideRouteManager::MESSAGE_FOREIGN);

        $manager->setFromPlannedRoute(new Ride(), $this->user(1), $this->plannedRoute($this->user(2), $this->line(10)));
    }

    public function testAPlannedRouteOfAnUnsavedOwnerIsNobodysOwn(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('wrapInTransaction');

        $manager = new RideRouteManager($entityManager, $this->createStub(RideRouteRepository::class), $this->createStub(PlannedRouteImporter::class));

        $this->expectException(RideRouteException::class);

        $manager->setFromPlannedRoute(new Ride(), new User(), $this->plannedRoute(new User(), $this->line(10)));
    }

    public function testAnOwnPlannedRouteIsCopiedAndTheOldRouteIsDisabledWithAccountAndTime(): void
    {
        $ride = new Ride();
        $user = $this->user(1);
        $plannedRoute = $this->plannedRoute($user, $this->line(61));

        $old = (new RideRoute())->setRide($ride)->setUser($this->user(2))->setPolyline('alt')->setDistance(3.0)->setElevations([1.0, 2.0]);

        $repository = $this->createMock(RideRouteRepository::class);
        $repository->expects($this->once())->method('findAllActiveForRide')->with($ride)->willReturn([$old]);

        $persisted = [];
        $entityManager = $this->transactionalEntityManager($ride, $persisted);

        $rideRoute = (new RideRouteManager($entityManager, $repository, $this->createStub(PlannedRouteImporter::class)))
            ->setFromPlannedRoute($ride, $user, $plannedRoute);

        $this->assertSame([$rideRoute], $persisted);
        $this->assertSame($ride, $rideRoute->getRide());
        $this->assertSame($user, $rideRoute->getUser());
        $this->assertTrue($rideRoute->isEnabled());
        $this->assertSame($plannedRoute->getPolyline(), $rideRoute->getPolyline());
        $this->assertCount(61, (array) $rideRoute->getElevations());
        $this->assertEqualsWithDelta(5.0, $rideRoute->getDistance(), 0.01);
        $this->assertSame(60.0, $rideRoute->getElevationGain());

        $this->assertFalse($old->isEnabled());
        $this->assertSame($user, $old->getDisabledBy());
        $this->assertEqualsWithDelta(time(), $old->getDisabledAt()?->getTimestamp(), 5);
        $this->assertNull($rideRoute->getDisabledAt());
        $this->assertNull($rideRoute->getDisabledBy());
        $this->assertSame('alt', $old->getPolyline(), 'Der ersetzte Verlauf eines anderen Kontos bleibt vorerst stehen.');
        $this->assertSame([1.0, 2.0], $old->getElevations());
        $this->assertSame(3.0, $old->getDistance());
    }

    public function testAFileIsReadLikeAPrivateImport(): void
    {
        $ride = new Ride();
        $user = $this->user(1);

        $importer = $this->createMock(PlannedRouteImporter::class);
        $importer->expects($this->once())->method('import')->with($user, '/tmp/datei', 'runde.gpx')->willReturn($this->plannedRoute($user, $this->line(61)));

        $repository = $this->createStub(RideRouteRepository::class);
        $repository->method('findAllActiveForRide')->willReturn([]);

        $persisted = [];
        $rideRoute = (new RideRouteManager($this->transactionalEntityManager($ride, $persisted), $repository, $importer))
            ->setFromFile($ride, $user, '/tmp/datei', 'runde.gpx');

        $this->assertSame([$rideRoute], $persisted);
        $this->assertSame($user, $rideRoute->getUser());
        $this->assertEqualsWithDelta(5.0, $rideRoute->getDistance(), 0.01);
    }

    public function testAnUnreadableFileKeepsTheMessageOfTheImporter(): void
    {
        $importer = $this->createStub(PlannedRouteImporter::class);
        $importer->method('import')->willThrowException(new PlannedRouteImportException(PlannedRouteImporter::MESSAGE_NOT_GPX));

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('wrapInTransaction');

        $this->expectException(RideRouteException::class);
        $this->expectExceptionMessage(PlannedRouteImporter::MESSAGE_NOT_GPX);

        (new RideRouteManager($entityManager, $this->createStub(RideRouteRepository::class), $importer))
            ->setFromFile(new Ride(), $this->user(1), '/tmp/datei', 'kurs.fit');
    }

    public function testARouteWithoutLengthIsRefused(): void
    {
        $user = $this->user(1);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('wrapInTransaction');

        $manager = new RideRouteManager($entityManager, $this->createStub(RideRouteRepository::class), $this->createStub(PlannedRouteImporter::class));

        foreach ([[], [new RoutePoint(53.25, 10.41)], [new RoutePoint(53.25, 10.41), new RoutePoint(53.25, 10.41)]] as $points) {
            try {
                $manager->setFromPlannedRoute(new Ride(), $user, $this->plannedRoute($user, $points));
                $this->fail('Ein Verlauf ohne Länge darf nicht an die Tour.');
            } catch (RideRouteException $exception) {
                $this->assertSame(RideRouteManager::MESSAGE_EMPTY, $exception->getMessage());
            }
        }
    }

    public function testTheCopyHasAtMostFiveThousandPoints(): void
    {
        // Alle 10 m ein Punkt: Die Grundtoleranz von 5 m dünnt nichts aus, erst die Grenze greift.
        $points = [];

        for ($i = 0; $i < 12_000; ++$i) {
            $points[] = new RoutePoint(48.0 + $i * 0.00009, 9.0, 300.0 + $i % 50);
        }

        $fitted = RideRouteManager::fit($points);

        $this->assertLessThanOrEqual(RideRoute::MAX_POINTS, count($fitted));
        $this->assertGreaterThan(RideRoute::MAX_POINTS / 2, count($fitted));
        $this->assertSame($points[0], $fitted[0]);
        $this->assertSame($points[11_999], $fitted[count($fitted) - 1]);
        $this->assertEqualsWithDelta(RouteGeometry::distanceKm($points), RouteGeometry::distanceKm($fitted), 0.01);
    }

    public function testAShortRouteIsCopiedPointByPoint(): void
    {
        // Enger als die Toleranz des Ausdünners: Unter der Grenze wird nicht angefasst.
        $points = [];

        for ($i = 0; $i < RideRoute::MAX_POINTS; ++$i) {
            $points[] = new RoutePoint(48.0 + $i * 0.00001, 9.0);
        }

        $this->assertSame($points, RideRouteManager::fit($points));
    }

    public function testReplacingTheOwnRouteClearsItAtOnce(): void
    {
        $ride = new Ride();
        $old = (new RideRoute())->setRide($ride)->setUser($this->user(1))->setPolyline('alt')->setElevations([1.0, 2.0])->setDistance(3.0);

        $repository = $this->createMock(RideRouteRepository::class);
        $repository->method('findAllActiveForRide')->willReturn([$old]);
        $repository->expects($this->never())->method('findDisabledCoursesOfUser');

        $persisted = [];
        // Dasselbe Konto als anderes Objekt: Verglichen wird die Nummer.
        $user = $this->user(1);
        (new RideRouteManager($this->transactionalEntityManager($ride, $persisted), $repository, $this->createStub(PlannedRouteImporter::class)))
            ->setFromPlannedRoute($ride, $user, $this->plannedRoute($user, $this->line(61)));

        $this->assertCount(1, $persisted);
        $this->assertFalse($old->isEnabled());
        $this->assertSame('', $old->getPolyline());
        $this->assertNull($old->getElevations());
        $this->assertSame(3.0, $old->getDistance());
    }

    /**
     * Auch ein Verlauf ohne Konto (inzwischen gelöscht) ist niemandes eigener.
     */
    #[DataProvider('foreignAuthors')]
    public function testRemovingAForeignRouteKeepsItsCourseForNow(?int $authorId, bool $admin): void
    {
        $ride = new Ride();
        $remover = $this->user(2);

        if ($admin) {
            $remover->setRoles(['ROLE_ADMIN']);
        }

        $current = (new RideRoute())->setRide($ride)->setUser(null !== $authorId ? $this->user($authorId) : null)->setPolyline('verlauf')->setElevations([1.0, 2.0]);

        $repository = $this->createMock(RideRouteRepository::class);
        $repository->method('findAllActiveForRide')->willReturn([$current]);
        $repository->expects($this->never())->method('findDisabledCoursesOfUser');

        $persisted = [];
        $manager = new RideRouteManager($this->transactionalEntityManager($ride, $persisted), $repository, $this->createStub(PlannedRouteImporter::class));

        $this->assertTrue($manager->remove($ride, $remover));
        $this->assertFalse($current->isEnabled());
        $this->assertSame($remover, $current->getDisabledBy());
        $this->assertNotNull($current->getDisabledAt());
        $this->assertSame('verlauf', $current->getPolyline());
        $this->assertSame([1.0, 2.0], $current->getElevations());
    }

    /**
     * @return iterable<string, array{?int, bool}>
     */
    public static function foreignAuthors(): iterable
    {
        yield 'anderes Konto' => [1, false];
        yield 'ohne Konto' => [null, false];
        yield 'Administration' => [1, true];
    }

    public function testRemovingTheOwnRouteClearsTheCourseAndKeepsTheRow(): void
    {
        $ride = new Ride();
        $author = $remover = $this->user(1);
        $earlier = (new RideRoute())->setRide($ride)->setUser($author)->setPolyline('frueher')->setEnabled(false);
        $current = (new RideRoute())->setRide($ride)->setUser($author)->setPolyline('verlauf')->setElevations([1.0, 2.0])->setDistance(7.5);

        $repository = $this->createStub(RideRouteRepository::class);
        $repository->method('findAllActiveForRide')->willReturnOnConsecutiveCalls([$current], []);
        $repository->method('findDisabledCoursesOfUser')->willReturn([$earlier]);

        $persisted = [];
        $entityManager = $this->transactionalEntityManager($ride, $persisted, calls: 2);
        $entityManager->expects($this->never())->method('remove');
        $manager = new RideRouteManager($entityManager, $repository, $this->createStub(PlannedRouteImporter::class));

        $this->assertTrue($manager->remove($ride, $remover));
        $this->assertFalse($current->isEnabled());
        $this->assertSame('', $current->getPolyline());
        $this->assertNull($current->getElevations());
        $this->assertSame('', $earlier->getPolyline());
        $this->assertSame($author, $current->getUser());
        $this->assertSame($remover, $current->getDisabledBy());
        $this->assertEqualsWithDelta(time(), $current->getDisabledAt()?->getTimestamp(), 5);
        $this->assertSame(7.5, $current->getDistance());
        $this->assertSame([], $persisted);

        $this->assertFalse($manager->remove($ride, $remover), 'Ohne Verlauf gibt es nichts zu entfernen.');
    }

    /**
     * Ein EntityManager, der die Transaktion ausführt und festhält, dass die Tour darin gesperrt wird.
     *
     * @param list<object> $persisted
     */
    private function transactionalEntityManager(Ride $ride, array &$persisted, int $calls = 1): EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject
    {
        // Als Objekt und nicht als Referenz auf eine Variable, damit die Rückrufe denselben Stand sehen.
        $state = new \ArrayObject(['inTransaction' => false]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->exactly($calls))->method('wrapInTransaction')->willReturnCallback(static function (callable $callback) use ($state): mixed {
            $state['inTransaction'] = true;

            try {
                return $callback();
            } finally {
                $state['inTransaction'] = false;
            }
        });
        $entityManager->expects($this->exactly($calls))->method('lock')->willReturnCallback(function (object $entity, LockMode|int $lockMode) use ($ride, $state): void {
            $this->assertTrue($state['inTransaction'], 'Die Sperre gehört in die Transaktion.');
            $this->assertSame($ride, $entity);
            $this->assertSame(LockMode::PESSIMISTIC_WRITE, $lockMode);
        });
        $entityManager->method('persist')->willReturnCallback(function (object $entity) use (&$persisted, $state): void {
            $this->assertTrue($state['inTransaction']);
            $persisted[] = $entity;
        });

        return $entityManager;
    }

    private function user(int $id): User
    {
        $user = new User();
        EntityIdHelper::setId($user, $id);

        return $user;
    }

    /**
     * @param list<RoutePoint> $points
     */
    private function plannedRoute(User $owner, array $points): PlannedRoute
    {
        return (new PlannedRoute())
            ->setUser($owner)
            ->setTitle('Heimweg Musterstraße')
            ->setPolyline(RouteGeometry::encodePolyline($points))
            ->setElevations(RouteGeometry::elevations($points));
    }

    /**
     * Geradeaus nach Norden, je Punkt rund 83 m und einen Meter höher.
     *
     * @return list<RoutePoint>
     */
    private function line(int $count): array
    {
        $points = [];

        for ($i = 0; $i < $count; ++$i) {
            $points[] = new RoutePoint(53.25 + $i * 0.00075, 10.41, 20.0 + $i);
        }

        return $points;
    }
}
