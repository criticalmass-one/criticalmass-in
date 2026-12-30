<?php declare(strict_types=1);

namespace App\Criticalmass\Visibility;

use App\Entity\Board;
use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Location;
use App\Entity\Participation;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\RideRoute;
use App\Entity\SocialNetworkProfile;
use App\Entity\Subride;
use App\Entity\Thread;
use App\Entity\Track;
use App\Entity\Weather;

/**
 * Zu welcher Stadt und welchem Forum ein Inhalt gehoert — und damit die eine
 * Regel dafuer, wann er offen ist: Er ist es, solange weder seine Stadt noch
 * sein Forum abgeschaltet ist.
 *
 * Fuer geladene Objekte gilt isOpen(), fuer Abfragen openCondition() mit
 * derselben Regel. Wer Geschlossenes trotzdem sieht, entscheidet
 * ContentVisibility.
 *
 * Eine abgesagte Tour (Ride::$enabled = false) ist etwas anderes: Sie bleibt
 * sichtbar und kommentierbar.
 */
final class ContentPlace
{
    /**
     * @return list<City|Board>
     */
    public static function placesOf(object $content): array
    {
        $places = match (true) {
            $content instanceof City, $content instanceof Board => [$content],
            $content instanceof Ride, $content instanceof CityCycle, $content instanceof Location => [$content->getCity()],
            $content instanceof Subride => self::placesOf($content->getRide()),
            $content instanceof Track,
            $content instanceof Participation,
            $content instanceof RideEstimate,
            $content instanceof RideRoute,
            $content instanceof Weather => self::placesOfNullable($content->getRide()),
            // Die Stadt der Tour zaehlt vor der eigenen Spalte: Die Tour laesst
            // sich umhaengen, die Spalte bleibt dabei stehen.
            $content instanceof Photo => null !== $content->getRide() ? self::placesOf($content->getRide()) : [$content->getCity()],
            $content instanceof Thread => [$content->getCity(), $content->getBoard()],
            $content instanceof Post => [
                $content->getCity(),
                ...self::placesOfNullable($content->getRide()),
                ...self::placesOfNullable($content->getPhoto()),
                ...self::placesOfNullable($content->getThread()),
            ],
            $content instanceof SocialNetworkProfile => [
                $content->getCity(),
                ...self::placesOfNullable($content->getRide()),
                ...self::placesOfNullable($content->getSubride()),
            ],
            default => [],
        };

        return array_values(array_filter($places));
    }

    public static function isOpen(object $content): bool
    {
        foreach (self::placesOf($content) as $place) {
            if (!$place->getEnabled()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Dieselbe Regel als DQL-Bedingung fuer den Alias $alias. Ohne Join, damit
     * sie sich an jede Abfrage haengen laesst, ohne Zeilen oder Zaehlungen zu
     * veraendern.
     *
     * @param class-string $class
     */
    public static function openCondition(string $class, string $alias): string
    {
        $place = $alias . '_place';

        $viaRide = static fn (string $field): string => sprintf(
            'NOT EXISTS (SELECT %1$s_ride.id FROM %2$s %1$s_ride JOIN %1$s_ride.city %1$s_ride_city WHERE %1$s_ride.id = IDENTITY(%3$s) AND %1$s_ride_city.enabled = false)',
            $place,
            Ride::class,
            $field,
        );
        $viaCity = static fn (string $field): string => sprintf(
            'NOT EXISTS (SELECT %1$s_city.id FROM %2$s %1$s_city WHERE %1$s_city.id = IDENTITY(%3$s) AND %1$s_city.enabled = false)',
            $place,
            City::class,
            $field,
        );

        $conditions = match ($class) {
            City::class, Board::class => [sprintf('(%1$s.enabled IS NULL OR %1$s.enabled = true)', $alias)],
            Ride::class, CityCycle::class, Location::class => [$viaCity($alias . '.city')],
            Subride::class, Track::class, Participation::class, RideEstimate::class, RideRoute::class, Weather::class => [$viaRide($alias . '.ride')],
            Photo::class => [
                $viaRide($alias . '.ride'),
                sprintf('(%s.ride IS NOT NULL OR %s)', $alias, $viaCity($alias . '.city')),
            ],
            Thread::class => [
                $viaCity($alias . '.city'),
                sprintf(
                    'NOT EXISTS (SELECT %1$s_board.id FROM %2$s %1$s_board WHERE %1$s_board.id = IDENTITY(%3$s.board) AND %1$s_board.enabled = false)',
                    $place,
                    Board::class,
                    $alias,
                ),
            ],
            Post::class => [
                $viaCity($alias . '.city'),
                $viaRide($alias . '.ride'),
                sprintf(
                    'NOT EXISTS (SELECT %1$s_photo.id FROM %2$s %1$s_photo LEFT JOIN %1$s_photo.ride %1$s_photo_ride LEFT JOIN %1$s_photo_ride.city %1$s_photo_ride_city LEFT JOIN %1$s_photo.city %1$s_photo_city'
                    . ' WHERE %1$s_photo.id = IDENTITY(%3$s.photo) AND (%1$s_photo_ride_city.enabled = false OR (%1$s_photo_ride.id IS NULL AND %1$s_photo_city.enabled = false)))',
                    $place,
                    Photo::class,
                    $alias,
                ),
                sprintf(
                    'NOT EXISTS (SELECT %1$s_thread.id FROM %2$s %1$s_thread LEFT JOIN %1$s_thread.city %1$s_thread_city LEFT JOIN %1$s_thread.board %1$s_thread_board'
                    . ' WHERE %1$s_thread.id = IDENTITY(%3$s.thread) AND (%1$s_thread_city.enabled = false OR %1$s_thread_board.enabled = false))',
                    $place,
                    Thread::class,
                    $alias,
                ),
            ],
            SocialNetworkProfile::class => [
                $viaCity($alias . '.city'),
                $viaRide($alias . '.ride'),
                sprintf(
                    'NOT EXISTS (SELECT %1$s_subride.id FROM %2$s %1$s_subride JOIN %1$s_subride.ride %1$s_subride_ride JOIN %1$s_subride_ride.city %1$s_subride_city'
                    . ' WHERE %1$s_subride.id = IDENTITY(%3$s.subride) AND %1$s_subride_city.enabled = false)',
                    $place,
                    Subride::class,
                    $alias,
                ),
            ],
            default => throw new \InvalidArgumentException(sprintf('"%s" gehoert zu keiner Stadt und keinem Forum.', $class)),
        };

        return implode(' AND ', $conditions);
    }

    /**
     * @return list<City|Board>
     */
    private static function placesOfNullable(?object $content): array
    {
        return null === $content ? [] : self::placesOf($content);
    }
}
