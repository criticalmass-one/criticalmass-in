<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\Matching;

use App\Entity\Ride;

/**
 * Ordnet einen Track der Tour zu, an deren Treffpunkt er zur Startzeit war und mit der er
 * danach weitergefahren ist.
 *
 * Bewusst nicht maßgeblich sind Anfang, Name und Gesamtdauer der Datei: Die meisten Leute
 * zeichnen von zu Hause bis nach Hause auf und benennen nichts um. Wer unterwegs dazustößt,
 * wird über die Strecken der anderen Teilnehmer erkannt.
 */
class TrackRideMatcher
{
    /**
     * Startfenster um die eingetragene Zeit. Eingetragen ist meist die Treffzeit; losgefahren
     * wird oft eine halbe Stunde später, und viele starten die Aufzeichnung erst dann
     * (Auswertung an den Prod-Tracks: typisch 30–45 Minuten nach der eingetragenen Zeit).
     */
    private const int WINDOW_BEFORE_SECONDS = 45 * 60;
    private const int WINDOW_AFTER_SECONDS = 75 * 60;

    /** Wer so nah am Treffpunkt war, hat ihn erreicht — es zählt der erste solche Punkt, nicht der nächste. */
    private const float REACHED_METERS = 150.0;

    /** So lange und so weit muss der Track ab dem Treffpunkt noch laufen, um als mitgefahren zu gelten. */
    private const int MIN_MINUTES_AFTER = 20;
    private const float MIN_KILOMETERS_AFTER = 3.0;

    /** Zeitraum nach der Abfahrt, in dem die gemeinsame Strecke mit anderen Teilnehmern zählt. */
    private const int SHARED_ROUTE_SECONDS = 4 * 60 * 60;
    private const float SHARED_ROUTE_RADIUS_METERS = 150.0;

    /** Ab hier gilt eine Tour als eindeutig, und so weit muss die zweitbeste dahinter liegen. */
    public const float STRONG_SCORE = 0.85;
    private const float MARGIN = 0.15;

    /** Unterhalb davon wird eine Tour nicht einmal vorgeschlagen. */
    private const float SUGGEST_SCORE = 0.3;

    /** Liegt kein Treffpunkt näher, braucht die Datei niemand zu prüfen. */
    private const float NEARBY_METERS = 50_000.0;

    /**
     * Längere Aufzeichnungen werden nicht automatisch zugeordnet, sondern zur Prüfung
     * abgelegt: Mit der Spanne wächst die Zahl der infrage kommenden Touren, und jede wird
     * gegen den Track gerechnet. Eine Tour samt An- und Heimfahrt passt in einen Tag; eine
     * Woche holte in der Saison Hunderte Touren als Kandidaten (Fund G3).
     */
    public const int MAX_TRACK_SPAN_SECONDS = 24 * 60 * 60;

    /** Höchstens so viele Touren in Reichweite werden je Aufzeichnung gegen sie gerechnet. */
    public const int MAX_EVALUATED_RIDES = 200;

    private const array NON_CYCLING_SPORTS = [
        'running', 'run', 'trail_running', 'walking', 'walk', 'hiking', 'hike', 'swimming', 'swim',
        'virtualrun', 'alpineski', 'backcountryski', 'nordicski', 'rowing', 'kayaking', 'canoeing',
        'inlineskate', 'iceskate', 'snowboard', 'snowshoe', 'yoga', 'workout', 'weighttraining',
    ];

    public function __construct(
        private readonly CandidateRideFinderInterface $rideFinder,
        private readonly ReferenceRouteProviderInterface $referenceRouteProvider,
    ) {
    }

    /**
     * @param list<TrackPoint> $points       der Zeit nach sortiert
     * @param list<int>        $excludeTrackIds Tracks, die nicht als Vergleichsstrecke dienen sollen
     */
    public function match(array $points, ?string $name = null, ?string $sport = null, array $excludeTrackIds = []): MatchResult
    {
        if (null !== $sport && $this->isNonCyclingSport($sport)) {
            return new MatchResult(MatchResult::NOT_CYCLING);
        }

        // Für die Zuordnung genügt ein Punkt je Sekunde; das begrenzt die Punkte im
        // Zeitfenster einer Tour, auch wenn eine Datei Tausende Punkte auf dieselbe Zeit legt.
        $points = self::onePerSecond($points);

        if (count($points) < 2) {
            return new MatchResult(MatchResult::NO_RIDE_NEARBY);
        }

        $first = $points[0]->timestamp;
        $last = $points[count($points) - 1]->timestamp;

        if ($last - $first > self::MAX_TRACK_SPAN_SECONDS) {
            return new MatchResult(MatchResult::REVIEW);
        }

        // Eine Tour kommt infrage, wenn ihr Startfenster den Track berührt oder der Track
        // in den Stunden nach ihrer Abfahrt läuft (Dazustoßen unterwegs).
        $rides = $this->rideFinder->findStartingBetween(
            (new \DateTimeImmutable('@' . ($first - self::SHARED_ROUTE_SECONDS)))->setTimezone(new \DateTimeZone('UTC')),
            (new \DateTimeImmutable('@' . ($last + self::WINDOW_BEFORE_SECONDS)))->setTimezone(new \DateTimeZone('UTC')),
        );

        $cumulative = $this->cumulativeKilometers($points);
        $matches = [];
        $anyNearby = false;
        $evaluated = 0;
        $tooMany = false;
        $bounds = self::boundingBox($points, self::NEARBY_METERS);

        foreach ($rides as $ride) {
            $anchor = $this->anchor($ride);

            if (null === $anchor) {
                continue;
            }

            // Eine Tour, deren Treffpunkt mehr als NEARBY_METERS von jedem Punkt des Tracks
            // entfernt liegt, kann weder über den Treffpunkt noch über die Strecken ihrer
            // Teilnehmer passen. Sie kostet sonst je eine Abfrage der Vergleichsstrecken —
            // bei einem Track über viele Tage für jede Tour weltweit (Fund G3). Erst der
            // billige Rahmen, dann der genaue Abstand: Punkte über die ganze Welt verteilt
            // spannen einen Rahmen um die ganze Welt auf.
            if (!self::insideBoundingBox($bounds, $anchor[0], $anchor[1])) {
                continue;
            }

            if (!$this->comesWithin($points, $anchor[0], $anchor[1], self::NEARBY_METERS)) {
                continue;
            }

            $anyNearby = true;

            // Mehr Touren in Reichweite hat keine echte Aufzeichnung eines Tages; dann
            // entscheidet ein Mensch, statt weiter Vergleichsstrecken zu laden.
            if (++$evaluated > self::MAX_EVALUATED_RIDES) {
                $tooMany = true;

                break;
            }

            $match = $this->evaluate($ride, $anchor, $points, $cumulative, $name, $excludeTrackIds);

            if ($match->score >= self::SUGGEST_SCORE) {
                $matches[] = $match;
            }
        }

        usort($matches, static fn (RideMatch $a, RideMatch $b): int => $b->score <=> $a->score);

        if ($tooMany) {
            return new MatchResult(MatchResult::REVIEW, $matches);
        }

        if ([] === $matches) {
            return new MatchResult($anyNearby ? MatchResult::REVIEW : MatchResult::NO_RIDE_NEARBY);
        }

        $best = $matches[0];
        $second = $matches[1] ?? null;

        if ($best->score >= self::STRONG_SCORE && (null === $second || $best->score - $second->score >= self::MARGIN)) {
            return new MatchResult(MatchResult::MATCHED, $matches);
        }

        return new MatchResult(MatchResult::REVIEW, $matches);
    }

    /**
     * @param array{0: float, 1: float, 2: bool} $anchor
     * @param list<TrackPoint>                   $points
     * @param list<float>                        $cumulative
     * @param list<int>                          $excludeTrackIds
     */
    private function evaluate(Ride $ride, array $anchor, array $points, array $cumulative, ?string $name, array $excludeTrackIds): RideMatch
    {
        [$latitude, $longitude, $cityCenterFallback] = $anchor;
        $start = $ride->getDateTime()->getTimestamp();

        $bestIndex = null;
        $bestDistance = null;
        $reachedIndex = null;
        $reachedDistance = null;
        $leftAfterReaching = false;
        $count = count($points);

        // Erst per binärer Suche an den Anfang des Startfensters springen, statt für jede
        // Tour alle Punkte davor durchzugehen.
        for ($index = self::firstIndexFrom($points, $start - self::WINDOW_BEFORE_SECONDS); $index < $count; ++$index) {
            $point = $points[$index];

            if ($point->timestamp > $start + self::WINDOW_AFTER_SECONDS) {
                break;
            }

            $distance = self::meters($point->latitude, $point->longitude, $latitude, $longitude);

            if (null === $bestDistance || $distance < $bestDistance) {
                $bestDistance = $distance;
                $bestIndex = $index;
            }

            // Der nächste Punkt des ersten Aufenthalts am Treffpunkt.
            if ($distance <= self::REACHED_METERS && !$leftAfterReaching && (null === $reachedDistance || $distance < $reachedDistance)) {
                $reachedIndex = $index;
                $reachedDistance = $distance;
            } elseif ($distance > self::REACHED_METERS && null !== $reachedIndex) {
                $leftAfterReaching = true;
            }
        }

        // Kommt die Tour am Ende zum Treffpunkt zurück, läge der nächste Punkt dort —
        // gemessen wird aber ab dem ersten Erreichen.
        if (null !== $reachedIndex) {
            $bestIndex = $reachedIndex;
            $bestDistance = $reachedDistance;
        }

        $lastIndex = count($points) - 1;
        $kilometersAfter = null !== $bestIndex ? $cumulative[$lastIndex] - $cumulative[$bestIndex] : 0.0;
        $minutesAfter = null !== $bestIndex ? intdiv($points[$lastIndex]->timestamp - $points[$bestIndex]->timestamp, 60) : 0;
        $rodeAlong = $kilometersAfter >= self::MIN_KILOMETERS_AFTER && $minutesAfter >= self::MIN_MINUTES_AFTER;

        $meetingScore = null === $bestDistance ? 0.0 : $this->meetingPointScore($bestDistance, $cityCenterFallback);

        if (!$rodeAlong) {
            $meetingScore *= 0.3;
        }

        $sharedKilometers = $this->sharedRouteKilometers($ride, $points, $cumulative, $start, $excludeTrackIds);
        $sharedScore = match (true) {
            $sharedKilometers >= 5.0 => 0.9,
            $sharedKilometers >= 3.0 => 0.6,
            $sharedKilometers >= 1.0 => 0.3,
            default => 0.0,
        };

        $nameMatches = $this->nameMatches($name, $ride);

        $score = max($meetingScore, $sharedScore);

        if ($meetingScore > 0.0 && $sharedScore > 0.0) {
            $score += 0.1;
        }

        if ($nameMatches && $score > 0.0) {
            $score += 0.05;
        }

        return new RideMatch(
            ride: $ride,
            score: min(1.0, $score),
            meetingPointDistance: $bestDistance,
            meetingPointTimestamp: null !== $bestIndex ? $points[$bestIndex]->timestamp : null,
            meetingPointIndex: $bestIndex,
            kilometersAfterMeetingPoint: round($kilometersAfter, 2),
            minutesAfterMeetingPoint: $minutesAfter,
            cityCenterFallback: $cityCenterFallback,
            sharedRouteKilometers: round($sharedKilometers, 2),
            nameMatches: $nameMatches,
        );
    }

    private function meetingPointScore(float $meters, bool $cityCenterFallback): float
    {
        if ($cityCenterFallback) {
            return match (true) {
                $meters <= 1_000 => 0.6,
                $meters <= 3_000 => 0.4,
                default => 0.0,
            };
        }

        return match (true) {
            $meters <= 150 => 1.0,
            $meters <= 300 => 0.9,
            $meters <= 600 => 0.6,
            $meters <= 1_500 => 0.3,
            default => 0.0,
        };
    }

    /**
     * Kilometer des Tracks nach der Abfahrt, die entlang der Strecke eines anderen Teilnehmers liegen.
     *
     * @param list<TrackPoint> $points
     * @param list<float>      $cumulative
     * @param list<int>        $excludeTrackIds
     */
    private function sharedRouteKilometers(Ride $ride, array $points, array $cumulative, int $start, array $excludeTrackIds): float
    {
        $routes = $this->referenceRouteProvider->routesForRide($ride, $excludeTrackIds);

        if ([] === $routes) {
            return 0.0;
        }

        $grid = new ProximityGrid(self::SHARED_ROUTE_RADIUS_METERS);

        foreach ($routes as $route) {
            $grid->addRoute($route);
        }

        $shared = 0.0;
        $previousIndex = 0;
        $previousNear = false;
        $count = count($points);

        for ($index = self::firstIndexFrom($points, $start); $index < $count; ++$index) {
            $point = $points[$index];

            if ($point->timestamp > $start + self::SHARED_ROUTE_SECONDS) {
                break;
            }

            $near = $grid->isNear($point->latitude, $point->longitude);

            if ($near && $previousNear) {
                $shared += $cumulative[$index] - $cumulative[$previousIndex];
            }

            $previousIndex = $index;
            $previousNear = $near;
        }

        return $shared;
    }

    /**
     * Treffpunkt der Tour, ersatzweise die Stadtmitte.
     *
     * @return array{0: float, 1: float, 2: bool}|null
     */
    private function anchor(Ride $ride): ?array
    {
        if (null !== $ride->getLatitude() && null !== $ride->getLongitude() && (0.0 !== $ride->getLatitude() || 0.0 !== $ride->getLongitude())) {
            return [$ride->getLatitude(), $ride->getLongitude(), false];
        }

        $city = $ride->getCity();

        if (null !== $city && null !== $city->getLatitude() && null !== $city->getLongitude()) {
            return [$city->getLatitude(), $city->getLongitude(), true];
        }

        return null;
    }

    /**
     * @param list<TrackPoint> $points
     */
    private function comesWithin(array $points, float $latitude, float $longitude, float $meters): bool
    {
        // Jeder zwanzigste Punkt reicht für eine Frage im Kilometerbereich.
        $count = count($points);

        for ($index = 0; $index < $count; $index += 20) {
            if (self::meters($points[$index]->latitude, $points[$index]->longitude, $latitude, $longitude) <= $meters) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rahmen um alle Punkte, um $meters nach allen Seiten erweitert.
     *
     * @param list<TrackPoint> $points
     *
     * @return array{0: float, 1: float, 2: float, 3: float} minLat, maxLat, minLon, maxLon
     */
    public static function boundingBox(array $points, float $meters): array
    {
        $minLatitude = $maxLatitude = $points[0]->latitude;
        $minLongitude = $maxLongitude = $points[0]->longitude;

        foreach ($points as $point) {
            $minLatitude = min($minLatitude, $point->latitude);
            $maxLatitude = max($maxLatitude, $point->latitude);
            $minLongitude = min($minLongitude, $point->longitude);
            $maxLongitude = max($maxLongitude, $point->longitude);
        }

        $latitudeMargin = $meters / 111_320.0;
        // Am Pol schrumpfen Längengrade auf null; dort gilt der ganze Umfang.
        $cosine = cos(deg2rad(max(abs($minLatitude), abs($maxLatitude)) + $latitudeMargin));
        $longitudeMargin = $cosine > 0.01 ? $meters / (111_320.0 * $cosine) : 360.0;

        return [
            $minLatitude - $latitudeMargin,
            $maxLatitude + $latitudeMargin,
            $minLongitude - $longitudeMargin,
            $maxLongitude + $longitudeMargin,
        ];
    }

    /**
     * @param array{0: float, 1: float, 2: float, 3: float} $bounds
     */
    public static function insideBoundingBox(array $bounds, float $latitude, float $longitude): bool
    {
        if ($latitude < $bounds[0] || $latitude > $bounds[1]) {
            return false;
        }

        // Ein Rahmen über die Datumsgrenze hinweg ist selten; dann nicht filtern.
        if ($bounds[2] < -180.0 || $bounds[3] > 180.0) {
            return true;
        }

        return $longitude >= $bounds[2] && $longitude <= $bounds[3];
    }

    private function nameMatches(?string $name, Ride $ride): bool
    {
        if (null === $name || '' === trim($name)) {
            return false;
        }

        $name = mb_strtolower($name);

        foreach (['critical', 'mass', 'kidical', 'critica', 'masa critica', 'massa'] as $needle) {
            if (str_contains($name, $needle)) {
                return true;
            }
        }

        $city = $ride->getCity()?->getCity();

        return null !== $city && '' !== $city && str_contains($name, mb_strtolower($city));
    }

    private function isNonCyclingSport(string $sport): bool
    {
        $normalized = strtolower(str_replace([' ', '-'], ['', '_'], trim($sport)));

        return in_array($normalized, self::NON_CYCLING_SPORTS, true);
    }

    /**
     * @param list<TrackPoint> $points
     *
     * @return list<float>
     */
    private function cumulativeKilometers(array $points): array
    {
        $cumulative = [0.0];
        $count = count($points);

        for ($index = 1; $index < $count; ++$index) {
            $cumulative[] = $cumulative[$index - 1] + self::meters(
                $points[$index - 1]->latitude,
                $points[$index - 1]->longitude,
                $points[$index]->latitude,
                $points[$index]->longitude,
            ) / 1000;
        }

        return $cumulative;
    }

    /**
     * Index des ersten Punkts mit einem Zeitstempel ab $timestamp (Punkte der Zeit nach sortiert).
     *
     * @param list<TrackPoint> $points
     */
    private static function firstIndexFrom(array $points, int $timestamp): int
    {
        $low = 0;
        $high = count($points);

        while ($low < $high) {
            $middle = intdiv($low + $high, 2);

            if ($points[$middle]->timestamp < $timestamp) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * @param list<TrackPoint> $points der Zeit nach sortiert
     *
     * @return list<TrackPoint>
     */
    private static function onePerSecond(array $points): array
    {
        $result = [];
        $lastTimestamp = null;

        foreach ($points as $point) {
            if ($point->timestamp !== $lastTimestamp) {
                $result[] = $point;
                $lastTimestamp = $point->timestamp;
            }
        }

        return $result;
    }

    public static function meters(float $latitude1, float $longitude1, float $latitude2, float $longitude2): float
    {
        $earthRadius = 6_371_000.0;
        $deltaLatitude = deg2rad($latitude2 - $latitude1);
        $deltaLongitude = deg2rad($longitude2 - $longitude1);

        $a = sin($deltaLatitude / 2) ** 2
            + cos(deg2rad($latitude1)) * cos(deg2rad($latitude2)) * sin($deltaLongitude / 2) ** 2;

        return 2 * $earthRadius * asin(min(1.0, sqrt($a)));
    }
}
