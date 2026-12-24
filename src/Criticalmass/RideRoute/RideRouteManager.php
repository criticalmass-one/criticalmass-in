<?php declare(strict_types=1);

namespace App\Criticalmass\RideRoute;

use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Criticalmass\PlannedRoute\PlannedRouteImportException;
use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;
use App\Criticalmass\PlannedRoute\RoutePointReducer;
use App\Entity\PlannedRoute;
use App\Entity\Ride;
use App\Entity\RideRoute;
use App\Entity\User;
use App\Repository\RideRouteRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Setzt, ersetzt und entfernt den Routenverlauf einer Tour.
 *
 * Die Tour bekommt immer eine eigene Kopie, auf höchstens 5.000 Punkte ausgedünnt.
 * Gekürzt wird nichts: Was in der Datei oder der Route steht, wird mit der Tour
 * öffentlich, Anfang und Ende eingeschlossen.
 *
 * Ersetzen und Entfernen löschen keine Zeile. Die bisherige wird deaktiviert und hält
 * fest, wer das wann getan hat. Verlauf und Höhen werden sofort geleert, wenn das Konto
 * sie selbst gesetzt hatte. War es ein anderes Konto, bleiben sie noch 30 Tage in der
 * Datenbank, damit sich Vandalismus rückgängig machen lässt (ClearDisabledRideRoutesCommand);
 * angezeigt werden sie nirgends mehr. Für die Administration gilt dasselbe: Auch ein
 * Eingriff der Moderation soll sich zurücknehmen lassen.
 */
class RideRouteManager
{
    public const string MESSAGE_FOREIGN = 'Bitte wähle eine deiner Routen.';
    public const string MESSAGE_EMPTY = 'Die Route enthält keinen Verlauf.';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RideRouteRepository $rideRouteRepository,
        private readonly PlannedRouteImporter $importer,
    ) {
    }

    /**
     * Aus einer GPX-Datei (auch .gpx.gz); gelesen wie beim Import einer privaten Route,
     * mit denselben Grenzen. Die Datei wird nicht aufbewahrt.
     *
     * @throws RideRouteException
     */
    public function setFromFile(Ride $ride, User $user, string $filePath, string $originalName): RideRoute
    {
        try {
            $imported = $this->importer->import($user, $filePath, $originalName);
        } catch (PlannedRouteImportException $exception) {
            throw new RideRouteException($exception->getMessage(), 0, $exception);
        }

        return $this->replace($ride, $user, RouteGeometry::decode($imported->getPolyline(), $imported->getElevations()));
    }

    /**
     * Aus einer eigenen privaten Route. Das Formular bietet nur die eigenen an; geprüft
     * wird hier trotzdem noch einmal — eine fremde Route an einer Tour wäre samt Anfang
     * und Ende öffentlich.
     *
     * @throws RideRouteException
     */
    public function setFromPlannedRoute(Ride $ride, User $user, PlannedRoute $plannedRoute): RideRoute
    {
        $ownerId = $plannedRoute->getUser()->getId();

        if (null === $ownerId || $ownerId !== $user->getId()) {
            throw new RideRouteException(self::MESSAGE_FOREIGN);
        }

        return $this->replace($ride, $user, RouteGeometry::decode($plannedRoute->getPolyline(), $plannedRoute->getElevations()));
    }

    /**
     * Nimmt der Tour ihren Routenverlauf. War es der eigene, werden er und die früheren
     * Verläufe dieses Kontos an der Tour sofort geleert. Wer einen fremden entfernt, leert
     * nichts, auch keinen eigenen früheren: Den hat vielleicht gerade der fremde verdrängt.
     * Die Zeilen bleiben als Nachweis stehen.
     *
     * @return bool ob es einen Verlauf gab
     */
    public function remove(Ride $ride, User $user): bool
    {
        return (bool) $this->entityManager->wrapInTransaction(function () use ($ride, $user): bool {
            $removed = $this->disableActive($ride, $user);

            if ([] === $removed) {
                return false;
            }

            if (array_any($removed, static fn (RideRoute $rideRoute): bool => self::isOwn($rideRoute, $user))) {
                foreach ($this->rideRouteRepository->findDisabledCoursesOfUser($ride, $user) as $rideRoute) {
                    $rideRoute->clearCourse();
                }
            }

            return true;
        });
    }

    /**
     * Höchstens RideRoute::MAX_POINTS Punkte. Ausgedünnt wird nur darüber; was darunter
     * bleibt, wird Punkt für Punkt übernommen.
     *
     * @param list<RoutePoint> $points
     *
     * @return list<RoutePoint>
     */
    public static function fit(array $points): array
    {
        return count($points) > RideRoute::MAX_POINTS ? RoutePointReducer::fit($points, RideRoute::MAX_POINTS) : $points;
    }

    /**
     * @param list<RoutePoint> $points
     *
     * @throws RideRouteException
     */
    private function replace(Ride $ride, User $user, array $points): RideRoute
    {
        $points = self::fit($points);
        $distance = RouteGeometry::distanceKm($points);

        if (count($points) < 2 || $distance <= 0.0) {
            throw new RideRouteException(self::MESSAGE_EMPTY);
        }

        $elevationGain = RouteGeometry::elevationGain($points);

        $rideRoute = (new RideRoute())
            ->setRide($ride)
            ->setUser($user)
            ->setPolyline(RouteGeometry::encodePolyline($points))
            ->setElevations(RouteGeometry::elevations($points))
            ->setDistance(round($distance, 3))
            ->setElevationGain(null !== $elevationGain ? round($elevationGain, 1) : null);

        $this->entityManager->wrapInTransaction(function () use ($ride, $user, $rideRoute): void {
            $this->disableActive($ride, $user);
            $this->entityManager->persist($rideRoute);
        });

        return $rideRoute;
    }

    /**
     * Sperrt die Tour, damit zwei gleichzeitige Änderungen nicht beide eine aktive Zeile
     * hinterlassen, setzt alle aktiven Verläufe der Tour auf inaktiv und leert die eigenen.
     * Nur innerhalb einer Transaktion aufrufen.
     *
     * @return list<RideRoute> die deaktivierten Verläufe
     */
    private function disableActive(Ride $ride, User $user): array
    {
        $this->entityManager->lock($ride, LockMode::PESSIMISTIC_WRITE);

        $active = $this->rideRouteRepository->findAllActiveForRide($ride);

        foreach ($active as $rideRoute) {
            $rideRoute->disable($user);

            if (self::isOwn($rideRoute, $user)) {
                $rideRoute->clearCourse();
            }
        }

        return $active;
    }

    private static function isOwn(RideRoute $rideRoute, User $user): bool
    {
        $authorId = $rideRoute->getUser()?->getId();

        return null !== $authorId && $authorId === $user->getId();
    }
}
