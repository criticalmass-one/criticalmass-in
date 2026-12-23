<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Criticalmass\PlannedRoute\RoutePoint;

/**
 * Liest und prüft, was der Editor an den Abschnitts-Endpunkt schickt:
 *
 *     {"profile": "trekking", "segments": [{"from": [lat, lon], "to": [lat, lon]}, …]}
 *
 * Geprüft wird, bevor irgendetwas an den Routing-Dienst geht — der rechnet sonst auch
 * quer durch Europa.
 */
final class SegmentRequestParser
{
    /** So viele Abschnitte nimmt ein Aufruf. Beim Ziehen eines Punkts fallen zwei an. */
    public const int MAX_SEGMENTS = 8;

    /** Luftlinie je Abschnitt, in Metern. */
    public const float MAX_SEGMENT_METERS = SegmentRequest::MAX_METERS;

    /** Größer wird eine Anfrage mit acht Abschnitten nicht. */
    public const int MAX_LENGTH = 4096;

    /**
     * @throws SegmentRequestException
     */
    public function parse(string $json): SegmentBatch
    {
        if ('' === $json || strlen($json) > self::MAX_LENGTH) {
            throw new SegmentRequestException();
        }

        try {
            $data = json_decode($json, true, 5, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new SegmentRequestException('', 0, $exception);
        }

        $profile = is_array($data) ? ($data['profile'] ?? null) : null;
        $rows = is_array($data) ? ($data['segments'] ?? null) : null;

        // Nur Namen aus der Liste: Der Dienst löst alles andere als Pfad auf.
        if (!is_string($profile) || null === RoutingProfile::tryFrom($profile)
            || !is_array($rows) || !array_is_list($rows)
            || [] === $rows || count($rows) > self::MAX_SEGMENTS) {
            throw new SegmentRequestException();
        }

        $segments = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new SegmentRequestException();
            }

            $from = $this->point($row['from'] ?? null);
            $to = $this->point($row['to'] ?? null);

            if (RouteGeometry::meters($from, $to) > self::MAX_SEGMENT_METERS) {
                throw new SegmentRequestException();
            }

            $segments[] = new SegmentRequest($from, $to);
        }

        return new SegmentBatch($profile, $segments);
    }

    /**
     * @throws SegmentRequestException
     */
    private function point(mixed $pair): RoutePoint
    {
        if (!is_array($pair) || !array_is_list($pair) || 2 !== count($pair)) {
            throw new SegmentRequestException();
        }

        [$latitude, $longitude] = $pair;

        if ((!is_int($latitude) && !is_float($latitude)) || (!is_int($longitude) && !is_float($longitude))) {
            throw new SegmentRequestException();
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;

        if (!SegmentRequest::isPlace($latitude, $longitude)) {
            throw new SegmentRequestException();
        }

        return new RoutePoint($latitude, $longitude);
    }
}
