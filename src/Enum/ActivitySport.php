<?php declare(strict_types=1);

namespace App\Enum;

/**
 * Sportart einer Aktivität. Die Quellen benennen sie uneinheitlich (Strava je nach
 * Sprache des Kontos, FIT und TCX auf Englisch) — fromLabel() führt das zusammen.
 */
enum ActivitySport: string
{
    case RIDE = 'ride';
    case EBIKE_RIDE = 'ebike_ride';
    case VIRTUAL_RIDE = 'virtual_ride';
    case WALK = 'walk';
    case HIKE = 'hike';
    case RUN = 'run';
    case SWIM = 'swim';
    case WATER = 'water';
    case WINTER = 'winter';
    case OTHER = 'other';

    private const array LABELS = [
        'ride' => self::RIDE, 'radfahrt' => self::RIDE, 'radfahren' => self::RIDE, 'cycling' => self::RIDE, 'biking' => self::RIDE,
        'gravel ride' => self::RIDE, 'gravelfahrt' => self::RIDE, 'mountain bike ride' => self::RIDE, 'mountainbike-fahrt' => self::RIDE,
        'e-bike ride' => self::EBIKE_RIDE, 'e-bike-fahrt' => self::EBIKE_RIDE, 'e-bike-radfahrt' => self::EBIKE_RIDE, 'ebikeride' => self::EBIKE_RIDE, 'e_biking' => self::EBIKE_RIDE,
        'e-mountain bike ride' => self::EBIKE_RIDE, 'e-mountainbike-fahrt' => self::EBIKE_RIDE,
        'virtual ride' => self::VIRTUAL_RIDE, 'virtuelle radfahrt' => self::VIRTUAL_RIDE, 'virtualride' => self::VIRTUAL_RIDE,
        'walk' => self::WALK, 'spaziergang' => self::WALK, 'walking' => self::WALK,
        'hike' => self::HIKE, 'wanderung' => self::HIKE, 'wandern' => self::HIKE, 'hiking' => self::HIKE,
        'run' => self::RUN, 'lauf' => self::RUN, 'running' => self::RUN, 'trail run' => self::RUN, 'traillauf' => self::RUN, 'virtual run' => self::RUN,
        'swim' => self::SWIM, 'schwimmen' => self::SWIM, 'swimming' => self::SWIM,
        'kayaking' => self::WATER, 'kajakfahren' => self::WATER, 'canoe' => self::WATER, 'kanufahren' => self::WATER, 'kanu' => self::WATER, 'kajak' => self::WATER, 'rowing' => self::WATER,
        'rudern' => self::WATER, 'stand up paddling' => self::WATER, 'stand-up-paddling' => self::WATER, 'stand-up-paddeln' => self::WATER, 'sail' => self::WATER, 'segeln' => self::WATER,
        'alpine ski' => self::WINTER, 'ski alpin' => self::WINTER, 'nordic ski' => self::WINTER, 'skilanglauf' => self::WINTER,
        'snowboard' => self::WINTER, 'snowboarden' => self::WINTER, 'ice skate' => self::WINTER, 'eislaufen' => self::WINTER, 'snowshoe' => self::WINTER, 'schneeschuhwandern' => self::WINTER,
    ];

    public static function fromLabel(?string $label): self
    {
        if (null === $label) {
            return self::OTHER;
        }

        return self::LABELS[mb_strtolower(trim($label))] ?? self::OTHER;
    }

    public function label(): string
    {
        return match ($this) {
            self::RIDE => 'Radfahrt',
            self::EBIKE_RIDE => 'E-Bike-Fahrt',
            self::VIRTUAL_RIDE => 'Virtuelle Radfahrt',
            self::WALK => 'Spaziergang',
            self::HIKE => 'Wanderung',
            self::RUN => 'Lauf',
            self::SWIM => 'Schwimmen',
            self::WATER => 'Wassersport',
            self::WINTER => 'Wintersport',
            self::OTHER => 'Sonstiges',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::RIDE, self::EBIKE_RIDE, self::VIRTUAL_RIDE => 'bicycle',
            self::WALK => 'walking',
            self::HIKE => 'hiking',
            self::RUN => 'running',
            self::SWIM => 'swimmer',
            self::WATER => 'water',
            self::WINTER => 'snowflake',
            self::OTHER => 'heartbeat',
        };
    }
}
