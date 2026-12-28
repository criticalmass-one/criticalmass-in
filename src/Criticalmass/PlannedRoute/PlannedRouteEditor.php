<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

use App\Criticalmass\PlannedRoute\Routing\RoutingPreference;
use App\Criticalmass\PlannedRoute\Routing\RoutingProfile;
use App\Entity\PlannedRoute;

/**
 * Übersetzt zwischen einer Route und dem, was der Editor im Browser liest und abschickt:
 * die kodierte Polylinie, die Höhen und die Stützpunkte als JSON.
 *
 * Dem Browser wird dabei nichts geglaubt, was sich nachrechnen lässt. Länge und Anstieg
 * rechnet der Server aus dem Verlauf, die Lage eines Stützpunkts liest er an dessen Index
 * aus der Polylinie, und die Polylinie selbst wird neu kodiert, bevor sie in die Zeile geht.
 */
class PlannedRouteEditor
{
    /**
     * Der Abschnitt folgt Wegen. Noch nicht gerechnet ist er, wenn nur zwei Punkte darin
     * liegen oder sein Stützpunkt `pending` trägt — das zweite nach einem Profilwechsel:
     * Der Abschnitt behält dann seinen alten Verlauf, bis der neue da ist.
     */
    public const string MODE_ROUTED = 'routed';

    /** Der Abschnitt ist eine gerade Linie. */
    public const string MODE_STRAIGHT = 'straight';

    /** Der Abschnitt stammt aus einer Datei und bleibt, wie er ist. */
    public const string MODE_IMPORTED = 'imported';

    public const array MODES = [self::MODE_ROUTED, self::MODE_STRAIGHT, self::MODE_IMPORTED];

    /** Zeichen der kodierten Polylinie; 20.000 Punkte brauchen selten mehr als die Hälfte. */
    public const int MAX_POLYLINE_LENGTH = 300_000;
    public const int MAX_ELEVATIONS_LENGTH = 400_000;
    public const int MAX_WAYPOINTS_LENGTH = 60_000;

    public const string MESSAGE_INVALID = 'Die Route konnte nicht gelesen werden.';
    public const string MESSAGE_TOO_SHORT = 'Die Route braucht mindestens zwei Punkte.';
    public const string MESSAGE_TOO_MANY_POINTS = 'Die Route hat zu viele Punkte.';
    public const string MESSAGE_TOO_MANY_WAYPOINTS = 'Die Route hat zu viele Stützpunkte.';

    /**
     * Die Werte für das Formular. Eine importierte Route war noch nie im Editor und hat
     * keine Stützpunkte: Sie werden hier abgeleitet und erst mit dem Speichern Teil der Route.
     *
     * Das Profil ist das, mit dem die Route gerechnet wurde; ohne Angabe (und bei einem Namen,
     * den es nicht mehr gibt) der Standard. Für die Streckenführung gilt dasselbe.
     *
     * @return array{polyline: string, waypoints: string, elevations: string, profile: string, preference: string}
     */
    public function formData(PlannedRoute $route): array
    {
        $waypoints = $route->getWaypoints() ?? RouteWaypointDeriver::waypoints(RouteGeometry::decode($route->getPolyline()));
        $elevations = $route->getElevations();

        return [
            'polyline' => $route->getPolyline(),
            'waypoints' => json_encode($waypoints, \JSON_THROW_ON_ERROR),
            'elevations' => null !== $elevations ? json_encode($elevations, \JSON_THROW_ON_ERROR) : '',
            'profile' => (RoutingProfile::tryFrom((string) $route->getProfile()) ?? RoutingProfile::DEFAULT)->value,
            'preference' => (RoutingPreference::tryFrom((string) $route->getPreference()) ?? RoutingPreference::DEFAULT)->value,
        ];
    }

    /**
     * Übernimmt den abgeschickten Stand in die Route. Geprüft wird alles, bevor sich an der
     * Route etwas ändert.
     *
     * `$profile` ist das Profil, mit dem der Editor Abschnitte rechnen ließ. In der Route
     * steht es nur, wenn sie überhaupt einen Abschnitt hat, der Wegen folgt — eine von Hand
     * gezeichnete oder importierte Route hat kein Profil. Für `$preference`, die
     * Streckenführung, gilt dasselbe.
     *
     * @throws PlannedRouteEditException
     */
    public function apply(PlannedRoute $route, string $polyline, string $waypoints, string $elevations, ?string $profile = null, ?string $preference = null): void
    {
        $routingProfile = null;

        if (null !== $profile && '' !== $profile) {
            $routingProfile = RoutingProfile::tryFrom($profile) ?? throw new PlannedRouteEditException(self::MESSAGE_INVALID);
        }

        $routingPreference = null;

        if (null !== $preference && '' !== $preference) {
            $routingPreference = RoutingPreference::tryFrom($preference) ?? throw new PlannedRouteEditException(self::MESSAGE_INVALID);
        }

        $coordinates = $this->coordinates($polyline);
        $heights = $this->elevations($elevations, count($coordinates));

        $points = [];

        foreach ($coordinates as $index => [$latitude, $longitude]) {
            $points[] = new RoutePoint($latitude, $longitude, $heights[$index] ?? null);
        }

        $marks = $this->waypoints($waypoints, $points);
        $distance = RouteGeometry::distanceKm($points);

        if ($distance <= 0.0) {
            throw new PlannedRouteEditException(self::MESSAGE_TOO_SHORT);
        }

        $elevationGain = RouteGeometry::elevationGain($points);

        $routed = $this->hasRoutedSegment($marks);

        $route
            ->setPolyline(RouteGeometry::encodePolyline($points))
            ->setElevations(RouteGeometry::elevations($points))
            ->setWaypoints($marks)
            ->setProfile($routed ? $routingProfile?->value : null)
            ->setPreference($routed ? $routingPreference?->value : null)
            ->setDistance(round($distance, 3))
            ->setElevationGain(null !== $elevationGain ? round($elevationGain, 1) : null)
            ->touch();
    }

    /**
     * Der erste Stützpunkt zählt nicht: Seine Art beschreibt keinen Abschnitt.
     *
     * @param list<array{lat: float, lon: float, i: int, mode: string, pending?: true}> $marks
     */
    private function hasRoutedSegment(array $marks): bool
    {
        foreach (array_slice($marks, 1) as $mark) {
            if (self::MODE_ROUTED === $mark['mode']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{float, float}>
     *
     * @throws PlannedRouteEditException
     */
    private function coordinates(string $polyline): array
    {
        if ('' === $polyline) {
            throw new PlannedRouteEditException(self::MESSAGE_TOO_SHORT);
        }

        if (strlen($polyline) > self::MAX_POLYLINE_LENGTH) {
            throw new PlannedRouteEditException(self::MESSAGE_TOO_MANY_POINTS);
        }

        $coordinates = RouteGeometry::decodeCoordinates($polyline);

        if (null === $coordinates) {
            throw new PlannedRouteEditException(self::MESSAGE_INVALID);
        }

        if (count($coordinates) < 2) {
            throw new PlannedRouteEditException(self::MESSAGE_TOO_SHORT);
        }

        if (count($coordinates) > PlannedRoute::MAX_POINTS) {
            throw new PlannedRouteEditException(self::MESSAGE_TOO_MANY_POINTS);
        }

        foreach ($coordinates as [$latitude, $longitude]) {
            // 0/0 ist nie ein Ort, sondern ein fehlender Wert.
            if (0.0 === $latitude && 0.0 === $longitude) {
                throw new PlannedRouteEditException(self::MESSAGE_INVALID);
            }
        }

        return $coordinates;
    }

    /**
     * Ein Wert je Punkt oder gar keine Höhen.
     *
     * @return list<float|null>|null
     *
     * @throws PlannedRouteEditException
     */
    private function elevations(string $json, int $count): ?array
    {
        if ('' === $json || 'null' === $json) {
            return null;
        }

        $values = $this->decodeList($json, self::MAX_ELEVATIONS_LENGTH, 2);

        if (count($values) !== $count) {
            throw new PlannedRouteEditException(self::MESSAGE_INVALID);
        }

        $elevations = [];

        foreach ($values as $value) {
            if (null === $value) {
                $elevations[] = null;

                continue;
            }

            if ((!is_int($value) && !is_float($value)) || !RoutePoint::isElevation((float) $value)) {
                throw new PlannedRouteEditException(self::MESSAGE_INVALID);
            }

            $elevations[] = round((float) $value, 1);
        }

        return $elevations;
    }

    /**
     * Stützpunkte zeigen mit `i` in die Polylinie: der erste auf den Anfang, der letzte auf
     * das Ende, dazwischen streng aufsteigend. Ihre Lage kommt aus der Polylinie.
     *
     * `pending` ist das Einzige, was sich hier nicht nachrechnen lässt: ob der Verlauf eines
     * Abschnitts noch zum gewählten Profil gehört. Übernommen wird nur ein echtes `true` an
     * einem Abschnitt, der Wegen folgt; der Editor fragt solche Abschnitte beim nächsten
     * Öffnen erneut.
     *
     * @param list<RoutePoint> $points
     *
     * @return list<array{lat: float, lon: float, i: int, mode: string, pending?: true}>
     *
     * @throws PlannedRouteEditException
     */
    private function waypoints(string $json, array $points): array
    {
        $values = $this->decodeList($json, self::MAX_WAYPOINTS_LENGTH, 3);

        if (count($values) > RouteWaypointDeriver::MAX_WAYPOINTS) {
            throw new PlannedRouteEditException(self::MESSAGE_TOO_MANY_WAYPOINTS);
        }

        if (count($values) < 2) {
            throw new PlannedRouteEditException(self::MESSAGE_TOO_SHORT);
        }

        $last = count($points) - 1;
        $previous = -1;
        $waypoints = [];

        foreach ($values as $position => $value) {
            $index = is_array($value) ? ($value['i'] ?? null) : null;
            $mode = is_array($value) ? ($value['mode'] ?? null) : null;

            if (!is_int($index) || $index <= $previous || $index > $last
                || (0 === $position && 0 !== $index)
                || !is_string($mode) || !in_array($mode, self::MODES, true)) {
                throw new PlannedRouteEditException(self::MESSAGE_INVALID);
            }

            $previous = $index;
            $waypoint = [
                'lat' => $points[$index]->latitude,
                'lon' => $points[$index]->longitude,
                'i' => $index,
                'mode' => $mode,
            ];

            if ($position > 0 && self::MODE_ROUTED === $mode && true === ($value['pending'] ?? null)) {
                $waypoint['pending'] = true;
            }

            $waypoints[] = $waypoint;
        }

        if ($previous !== $last) {
            throw new PlannedRouteEditException(self::MESSAGE_INVALID);
        }

        return $waypoints;
    }

    /**
     * @return list<mixed>
     *
     * @throws PlannedRouteEditException
     */
    private function decodeList(string $json, int $maxLength, int $depth): array
    {
        if (strlen($json) > $maxLength) {
            throw new PlannedRouteEditException(self::MESSAGE_INVALID);
        }

        try {
            $values = json_decode($json, true, $depth, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new PlannedRouteEditException(self::MESSAGE_INVALID, 0, $exception);
        }

        if (!is_array($values) || !array_is_list($values)) {
            throw new PlannedRouteEditException(self::MESSAGE_INVALID);
        }

        return $values;
    }
}
