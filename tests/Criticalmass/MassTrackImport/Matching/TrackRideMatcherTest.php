<?php declare(strict_types=1);

namespace Tests\Criticalmass\MassTrackImport\Matching;

use App\Criticalmass\MassTrackImport\Matching\CandidateRideFinderInterface;
use App\Criticalmass\MassTrackImport\Matching\MatchResult;
use App\Criticalmass\MassTrackImport\Matching\ReferenceRouteProviderInterface;
use App\Criticalmass\MassTrackImport\Matching\TrackPoint;
use App\Criticalmass\MassTrackImport\Matching\TrackRideMatcher;
use App\Entity\City;
use App\Entity\Ride;
use PHPUnit\Framework\TestCase;

class TrackRideMatcherTest extends TestCase
{
    // Hamburg: Wohnung in Eimsbüttel, Treffpunkt Planetarium, Strecke Richtung Süden.
    private const array HOME = [53.5752, 9.9530];
    private const array MEETING_POINT = [53.5918, 10.0089];
    private const array ROUTE = [[53.5918, 10.0089], [53.5700, 10.0150], [53.5500, 10.0000], [53.5450, 9.9700], [53.5600, 9.9500]];

    /** Samstag, 28.11.2026, 18:00 UTC (19:00 Ortszeit). */
    private const int RIDE_START = 1795888800;

    /** @var list<Ride> */
    private array $rides = [];

    /** @var array<int, list<list<array{0: float, 1: float}>>> */
    private array $routes = [];

    private int $routeLookups = 0;

    public function testARideFromHomeToTheMeetingPointAndBackIsMatched(): void
    {
        $ride = $this->ride(self::RIDE_START, self::MEETING_POINT);

        // 20 Minuten Anfahrt, ab 17:45 UTC am Treffpunkt, 15 Minuten warten, Tour, heimfahren.
        $points = $this->path([self::HOME, self::MEETING_POINT], self::RIDE_START - 35 * 60);
        $points = $this->wait($points, self::RIDE_START + 5 * 60);
        $points = $this->continue($points, [...self::ROUTE, self::HOME]);

        $result = $this->matcher()->match($points, 'Abendradfahrt');

        self::assertSame(MatchResult::MATCHED, $result->status);
        $best = $result->best();
        self::assertNotNull($best);
        self::assertSame($ride, $best->ride);
        self::assertLessThan(50, $best->meetingPointDistance);
        self::assertGreaterThan(10, $best->kilometersAfterMeetingPoint);
    }

    public function testARecordingStartedAtTheMeetingPointAtDepartureIsMatched(): void
    {
        $ride = $this->ride(self::RIDE_START, self::MEETING_POINT);

        // Eingetragen ist die Treffzeit; die Aufzeichnung beginnt 40 Minuten später mit der Abfahrt.
        $points = $this->path([self::MEETING_POINT, ...self::ROUTE, self::MEETING_POINT], self::RIDE_START + 40 * 60);

        $result = $this->matcher()->match($points);

        self::assertSame(MatchResult::MATCHED, $result->status);
        $best = $result->best();
        self::assertNotNull($best);
        self::assertSame($ride, $best->ride);
        self::assertSame(0, $best->meetingPointIndex);
    }

    public function testSomeonePassingTheMeetingPointWithoutRidingAlongIsNotMatched(): void
    {
        $this->ride(self::RIDE_START, self::MEETING_POINT);

        // Fährt um 18:00 UTC am Treffpunkt vorbei und ist zwei Minuten später zu Hause.
        $points = $this->path([self::HOME, self::MEETING_POINT, [53.5930, 10.0150]], self::RIDE_START - 20 * 60);

        $result = $this->matcher()->match($points);

        self::assertNotSame(MatchResult::MATCHED, $result->status);
    }

    public function testTwoRidesAtTheSamePlaceAndTimeGoToReview(): void
    {
        $criticalMass = $this->ride(self::RIDE_START, self::MEETING_POINT, 'Critical Mass Hamburg');
        $kidicalMass = $this->ride(self::RIDE_START + 10 * 60, self::MEETING_POINT, 'Kidical Mass Hamburg');

        $points = $this->path([self::HOME, self::MEETING_POINT], self::RIDE_START - 35 * 60);
        $points = $this->wait($points, self::RIDE_START + 5 * 60);
        $points = $this->continue($points, self::ROUTE);

        $result = $this->matcher()->match($points);

        self::assertSame(MatchResult::REVIEW, $result->status);
        self::assertCount(2, $result->matches);
        self::assertEqualsCanonicalizing([$criticalMass, $kidicalMass], [$result->matches[0]->ride, $result->matches[1]->ride]);
    }

    public function testTheRideAtTheRightTimeWinsOverAnEarlierOneElsewhereInTheCity(): void
    {
        $this->ride(self::RIDE_START - 5 * 3600, [53.5511, 9.9937], 'Kidical Mass Hamburg');
        $criticalMass = $this->ride(self::RIDE_START, self::MEETING_POINT);

        $points = $this->path([self::HOME, self::MEETING_POINT], self::RIDE_START - 35 * 60);
        $points = $this->wait($points, self::RIDE_START + 5 * 60);
        $points = $this->continue($points, self::ROUTE);

        $result = $this->matcher()->match($points);

        self::assertSame(MatchResult::MATCHED, $result->status);
        self::assertSame($criticalMass, $result->best()?->ride);
    }

    public function testSomeoneJoiningOnTheWayIsMatchedThroughTheOtherParticipantsRoutes(): void
    {
        $ride = $this->ride(self::RIDE_START, self::MEETING_POINT);
        $this->routes[spl_object_id($ride)] = [self::ROUTE];

        // Stößt eine halbe Stunde nach der Abfahrt am zweiten Wegpunkt dazu, nie am Treffpunkt.
        $points = $this->path([[53.5600, 10.0400], self::ROUTE[1]], self::RIDE_START + 15 * 60);
        $points = $this->continue($points, array_slice(self::ROUTE, 2));

        $result = $this->matcher()->match($points);

        self::assertSame(MatchResult::MATCHED, $result->status);
        $best = $result->best();
        self::assertNotNull($best);
        self::assertSame($ride, $best->ride);
        self::assertGreaterThan(5, $best->sharedRouteKilometers);
    }

    public function testATrackFarFromAnyRideIsDiscarded(): void
    {
        $this->ride(self::RIDE_START, self::MEETING_POINT);

        // Am selben Abend in München.
        $points = $this->path([[48.1374, 11.5755], [48.1500, 11.6000], [48.1300, 11.6200]], self::RIDE_START - 10 * 60);

        self::assertSame(MatchResult::NO_RIDE_NEARBY, $this->matcher()->match($points)->status);
    }

    public function testARunIsDiscardedEvenAtTheMeetingPoint(): void
    {
        $this->ride(self::RIDE_START, self::MEETING_POINT);

        $points = $this->path([self::HOME, self::MEETING_POINT], self::RIDE_START - 35 * 60);
        $points = $this->continue($points, self::ROUTE);

        self::assertSame(MatchResult::NOT_CYCLING, $this->matcher()->match($points, 'Feierabendlauf', 'running')->status);
    }

    public function testARideWithoutMeetingPointIsOnlySuggested(): void
    {
        $ride = $this->ride(self::RIDE_START, null);

        $points = $this->path([self::HOME, [53.5511, 9.9937]], self::RIDE_START - 35 * 60);
        $points = $this->wait($points, self::RIDE_START + 5 * 60);
        $points = $this->continue($points, self::ROUTE);

        $result = $this->matcher()->match($points);

        self::assertSame(MatchResult::REVIEW, $result->status);
        $best = $result->best();
        self::assertNotNull($best);
        self::assertSame($ride, $best->ride);
        self::assertTrue($best->cityCenterFallback);
    }

    public function testARideAcrossMidnightUtcIsMatched(): void
    {
        // São Paulo, Abfahrt 20:30 Ortszeit = 23:30 UTC; die Aufzeichnung endet am nächsten UTC-Tag.
        $meetingPoint = [-23.5614, -46.6559];
        $start = self::RIDE_START + 5 * 3600 + 30 * 60;
        $ride = $this->ride($start, $meetingPoint, 'Bicicletada São Paulo', [-23.5505, -46.6333]);

        $points = $this->path([[-23.5800, -46.6700], $meetingPoint], $start - 30 * 60);
        $points = $this->wait($points, $start + 5 * 60);
        $points = $this->continue($points, [[-23.5500, -46.6400], [-23.5300, -46.6300], [-23.5450, -46.6100], [-23.5800, -46.6700]]);

        self::assertGreaterThan($start + 3600, $points[count($points) - 1]->timestamp);

        $result = $this->matcher()->match($points);

        self::assertSame(MatchResult::MATCHED, $result->status);
        self::assertSame($ride, $result->best()?->ride);
    }

    public function testRecordingsSpanningMoreThanAWeekAreParkedWithoutScoringEveryRide(): void
    {
        $this->ride(self::RIDE_START, self::MEETING_POINT);

        $points = $this->path([self::HOME, self::MEETING_POINT, ...self::ROUTE], self::RIDE_START - 35 * 60);
        // Ein einzelner Punkt Wochen später holte sonst jede Tour dazwischen als Kandidat.
        $points[] = new TrackPoint(self::HOME[0], self::HOME[1], self::RIDE_START + TrackRideMatcher::MAX_TRACK_SPAN_SECONDS);

        $result = $this->matcher()->match($points);

        self::assertSame(MatchResult::REVIEW, $result->status);
        self::assertSame([], $result->matches);
    }

    public function testManyPointsPerSecondAcrossManyRidesStayFast(): void
    {
        // Fund G1/G4: 200.000 Punkte, alle im Startfenster von 150 Touren derselben Nacht.
        for ($i = 0; $i < 150; ++$i) {
            $this->ride(self::RIDE_START + $i * 10, [self::MEETING_POINT[0] + $i * 0.01, self::MEETING_POINT[1]]);
        }

        $points = [];

        for ($i = 0; $i < 200_000; ++$i) {
            $points[] = new TrackPoint(self::MEETING_POINT[0] + ($i % 100) * 0.0001, self::MEETING_POINT[1], self::RIDE_START + intdiv($i, 100));
        }

        $start = microtime(true);
        $this->matcher()->match($points);

        self::assertLessThan(5.0, microtime(true) - $start);
    }

    public function testReferenceRoutesWithHugeJumpsAreNotDensified(): void
    {
        $ride = $this->ride(self::RIDE_START, self::MEETING_POINT);

        // Eine präparierte Strecke springt 2.000-mal zwischen Hamburg und Sydney hin und her;
        // aufgefüllt im 75-m-Raster wären das Milliarden Punkte.
        $jumps = [];

        for ($i = 0; $i < 2_000; ++$i) {
            $jumps[] = 0 === $i % 2 ? self::MEETING_POINT : [-33.8688, 151.2093];
        }

        $this->routes[spl_object_id($ride)] = [$jumps];

        $points = $this->path([self::MEETING_POINT, ...self::ROUTE], self::RIDE_START + 10 * 60);

        $start = microtime(true);
        $this->matcher()->match($points);

        self::assertLessThan(2.0, microtime(true) - $start);
    }

    /**
     * Fund G3: Jede Tour im Zeitfenster kostete eine Abfrage nach den Strecken der
     * anderen Teilnehmer, auch wenn sie am anderen Ende der Welt startete. Touren
     * ausserhalb des Gebiets der Aufzeichnung fragen jetzt gar nicht erst.
     */
    public function testRidesFarAwayFromTheRecordingAreNotLookedAt(): void
    {
        $ride = $this->ride(self::RIDE_START, self::MEETING_POINT);

        for ($i = 0; $i < 200; ++$i) {
            // Dieselbe Nacht, aber in Muenchen, Sydney, Lima ...
            $this->ride(self::RIDE_START + $i * 10, [48.1374 - ($i % 50), 11.5755 + $i * 0.5], 'Critical Mass Anderswo', [48.1374 - ($i % 50), 11.5755 + $i * 0.5]);
        }

        $points = $this->path([self::HOME, self::MEETING_POINT], self::RIDE_START - 35 * 60);
        $points = $this->wait($points, self::RIDE_START + 5 * 60);
        $points = $this->continue($points, self::ROUTE);

        $result = $this->matcher()->match($points);

        self::assertSame(MatchResult::MATCHED, $result->status);
        self::assertSame($ride, $result->best()?->ride);
        self::assertLessThanOrEqual(1, $this->routeLookups, 'Nur die Tour in der Naehe darf Strecken nachladen.');
    }

    /**
     * Eine Critical Mass dauert Stunden, keinen Tag. Eine Aufzeichnung ueber mehr
     * als 24 Stunden geht in die Pruefung, statt die Touren mehrerer Tage zu laden.
     */
    public function testRecordingsSpanningMoreThanADayAreParked(): void
    {
        $this->ride(self::RIDE_START, self::MEETING_POINT);

        $points = $this->path([self::HOME, self::MEETING_POINT, ...self::ROUTE], self::RIDE_START - 35 * 60);
        $points[] = new TrackPoint(self::HOME[0], self::HOME[1], self::RIDE_START + 26 * 3600);

        $result = $this->matcher()->match($points);

        self::assertSame(MatchResult::REVIEW, $result->status);
        self::assertSame([], $result->matches);
    }

    /**
     * Einwand zu #1674: Der alte Test spannte mit Punkten bei ±179,99 einfach den
     * ganzen Laengenbereich auf und pruefte den Zweig ueber die Datumsgrenze nie.
     */
    public function testTheBoundingBoxCopesWithTheDateLine(): void
    {
        // Ein Punkt kurz vor der Datumsgrenze; der Rand von 1 km reicht darueber hinaus.
        $box = TrackRideMatcher::boundingBox([new TrackPoint(0.0, 179.9999, 0)], 1000.0);

        self::assertGreaterThan(180.0, $box[3], 'Der Rahmen muss die Datumsgrenze ueberschreiten.');
        self::assertTrue(TrackRideMatcher::insideBoundingBox($box, 0.0, -179.999), 'Ein Treffpunkt jenseits der Grenze liegt 200 m entfernt.');
        self::assertFalse(TrackRideMatcher::insideBoundingBox($box, 1.0, -179.999), 'Die Breite filtert weiter.');
    }

    public function testTheBoundingBoxExcludesFarAnchorsAwayFromTheDateLine(): void
    {
        $box = TrackRideMatcher::boundingBox([new TrackPoint(53.55, 9.99, 0), new TrackPoint(53.60, 10.05, 60)], 1000.0);

        self::assertTrue(TrackRideMatcher::insideBoundingBox($box, 53.56, 10.0));
        self::assertFalse(TrackRideMatcher::insideBoundingBox($box, 53.56, 10.2));
        self::assertFalse(TrackRideMatcher::insideBoundingBox($box, 48.14, 11.58));
    }

    /**
     * Einwand zu #1674: Zwei Punkte an entgegengesetzten Enden der Welt spannten
     * einen Rahmen um die ganze Welt auf, und jede Tour des Tages lud wieder ihre
     * Vergleichsstrecken.
     */
    public function testPointsSpreadAcrossTheWorldDoNotLoadRoutesForFarRides(): void
    {
        $ride = $this->ride(self::RIDE_START, self::MEETING_POINT);

        for ($i = 0; $i < 200; ++$i) {
            $this->ride(self::RIDE_START + $i * 10, [48.1374 - ($i % 50), 11.5755 + $i * 0.5], 'Critical Mass Anderswo', [48.1374 - ($i % 50), 11.5755 + $i * 0.5]);
        }

        $points = $this->path([self::HOME, self::MEETING_POINT], self::RIDE_START - 35 * 60);
        $points = $this->wait($points, self::RIDE_START + 5 * 60);
        $points = $this->continue($points, self::ROUTE);
        array_unshift($points, new TrackPoint(-60.0, -179.0, $points[0]->timestamp - 60));
        $points[] = new TrackPoint(70.0, 179.0, $points[count($points) - 1]->timestamp + 60);

        $result = $this->matcher()->match($points);

        self::assertLessThanOrEqual(1, $this->routeLookups, 'Nur die Tour in der Naehe darf Strecken nachladen.');
        self::assertSame($ride, $result->best()?->ride);
    }

    public function testTooManyRidesWithinReachGoToReviewWithoutLoadingAllRoutes(): void
    {
        for ($i = 0; $i < TrackRideMatcher::MAX_EVALUATED_RIDES + 50; ++$i) {
            $this->ride(self::RIDE_START + $i, self::MEETING_POINT);
        }

        $points = $this->path([self::HOME, self::MEETING_POINT], self::RIDE_START - 35 * 60);
        $points = $this->wait($points, self::RIDE_START + 5 * 60);
        $points = $this->continue($points, self::ROUTE);

        $result = $this->matcher()->match($points);

        self::assertSame(MatchResult::REVIEW, $result->status);
        self::assertLessThanOrEqual(TrackRideMatcher::MAX_EVALUATED_RIDES, $this->routeLookups);
    }

    private function matcher(): TrackRideMatcher
    {
        $rides = &$this->rides;
        $routes = &$this->routes;
        $lookups = &$this->routeLookups;

        $finder = new class($rides) implements CandidateRideFinderInterface {
            /** @param list<Ride> $rides */
            public function __construct(private array &$rides)
            {
            }

            public function findStartingBetween(\DateTimeInterface $from, \DateTimeInterface $until): array
            {
                return array_values(array_filter(
                    $this->rides,
                    static fn (Ride $ride): bool => $ride->getDateTime() >= $from && $ride->getDateTime() <= $until,
                ));
            }
        };

        $provider = new class($routes, $lookups) implements ReferenceRouteProviderInterface {
            /** @param array<int, list<list<array{0: float, 1: float}>>> $routes */
            public function __construct(private array &$routes, private int &$lookups)
            {
            }

            public function routesForRide(Ride $ride, array $excludeTrackIds = []): array
            {
                ++$this->lookups;

                return $this->routes[spl_object_id($ride)] ?? [];
            }
        };

        return new TrackRideMatcher($finder, $provider);
    }

    /**
     * @param array{0: float, 1: float}|null $meetingPoint
     * @param array{0: float, 1: float}      $cityCenter
     */
    private function ride(int $start, ?array $meetingPoint, string $title = 'Critical Mass Hamburg', array $cityCenter = [53.5511, 9.9937]): Ride
    {
        $city = new City();
        $city->setCity(explode(' ', $title)[count(explode(' ', $title)) - 1]);
        $city->setLatitude($cityCenter[0]);
        $city->setLongitude($cityCenter[1]);

        $ride = new Ride();
        $ride->setTitle($title);
        $ride->setCity($city);
        $ride->setDateTime((new \DateTime('@' . $start))->setTimezone(new \DateTimeZone('UTC')));
        $ride->setLatitude($meetingPoint[0] ?? null);
        $ride->setLongitude($meetingPoint[1] ?? null);

        $this->rides[] = $ride;

        return $ride;
    }

    /**
     * Ein Punkt alle zehn Sekunden bei 15 km/h entlang der Wegpunkte.
     *
     * @param list<array{0: float, 1: float}> $waypoints
     *
     * @return list<TrackPoint>
     */
    private function path(array $waypoints, int $start): array
    {
        return $this->continue([new TrackPoint($waypoints[0][0], $waypoints[0][1], $start)], array_slice($waypoints, 1));
    }

    /**
     * @param list<TrackPoint>                $points
     * @param list<array{0: float, 1: float}> $waypoints
     *
     * @return list<TrackPoint>
     */
    private function continue(array $points, array $waypoints): array
    {
        $speed = 15 / 3.6;

        foreach ($waypoints as $waypoint) {
            $last = $points[count($points) - 1];
            $distance = TrackRideMatcher::meters($last->latitude, $last->longitude, $waypoint[0], $waypoint[1]);
            $steps = max(1, (int) ceil($distance / ($speed * 10)));

            for ($step = 1; $step <= $steps; ++$step) {
                $fraction = $step / $steps;
                $points[] = new TrackPoint(
                    $last->latitude + ($waypoint[0] - $last->latitude) * $fraction,
                    $last->longitude + ($waypoint[1] - $last->longitude) * $fraction,
                    $last->timestamp + (int) round($distance * $fraction / $speed),
                );
            }
        }

        return $points;
    }

    /**
     * Steht bis zum angegebenen Zeitpunkt am letzten Ort.
     *
     * @param list<TrackPoint> $points
     *
     * @return list<TrackPoint>
     */
    private function wait(array $points, int $until): array
    {
        $last = $points[count($points) - 1];

        for ($time = $last->timestamp + 30; $time <= $until; $time += 30) {
            $points[] = new TrackPoint($last->latitude, $last->longitude, $time);
        }

        return $points;
    }
}
