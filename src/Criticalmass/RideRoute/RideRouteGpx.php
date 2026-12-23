<?php declare(strict_types=1);

namespace App\Criticalmass\RideRoute;

use App\Criticalmass\PlannedRoute\PlannedRouteGpxWriter;
use App\Criticalmass\PlannedRoute\RouteGeometry;
use App\Entity\Ride;
use App\Entity\RideRoute;

/**
 * Der Routenverlauf einer Tour als GPX zum Nachfahren — dieselbe Form wie bei einer
 * privaten Route (ein Track ohne Zeit), nur mit einem Namen, den ein Gerät ganz zeigt.
 */
class RideRouteGpx
{
    /** Viele Geräte zeigen vom Namen eines Tracks nur die ersten 15 Zeichen. */
    public const int MAX_NAME_LENGTH = 15;

    public function __construct(private readonly PlannedRouteGpxWriter $writer)
    {
    }

    public function write(Ride $ride, RideRoute $rideRoute): string
    {
        return $this->writer->writePoints(self::name($ride), RouteGeometry::decode($rideRoute->getPolyline(), $rideRoute->getElevations()));
    }

    /**
     * Datum zuerst, damit beim Kürzen die Stadt verliert und nicht der Tag:
     * „08.01. Hamburg“. Passt das nicht, fällt erst der zweite Punkt weg
     * („08.01 Stuttgart“), dann wird hart gekürzt. Der Tag ist der Ortstag der Tour.
     */
    public static function name(Ride $ride): string
    {
        $city = trim((string) $ride->getCity()?->getCity());
        $day = self::localDay($ride)?->format('d.m');

        if (null === $day) {
            return self::cut($city);
        }

        foreach ([$day . '. ' . $city, $day . ' ' . $city] as $name) {
            if (mb_strlen($name) <= self::MAX_NAME_LENGTH) {
                return trim($name);
            }
        }

        return self::cut($day . ' ' . $city);
    }

    /**
     * Dateiname für den Download: Stadt und Ortstag, nur Kleinbuchstaben, Ziffern und Striche.
     */
    public static function filename(Ride $ride): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $ride->getCity()?->getMainSlug()?->getSlug())), '-');
        $name = implode('-', array_filter([$slug, self::localDay($ride)?->format('Y-m-d')]));

        return ('' !== $name ? $name : 'route') . '.gpx';
    }

    private static function localDay(Ride $ride): ?\DateTimeImmutable
    {
        $dateTime = $ride->getDateTime();

        if (null === $dateTime) {
            return null;
        }

        try {
            $timezone = new \DateTimeZone((string) $ride->getCity()?->getTimezone());
        } catch (\Exception) {
            $timezone = new \DateTimeZone('UTC');
        }

        return \DateTimeImmutable::createFromInterface($dateTime)->setTimezone($timezone);
    }

    private static function cut(string $name): string
    {
        return trim(mb_substr($name, 0, self::MAX_NAME_LENGTH));
    }
}
