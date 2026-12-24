<?php declare(strict_types=1);

namespace App\Security\ApiToken;

/**
 * Rechte, die ein API-Token bekommen kann. Jedes gibt ein Administrator
 * einzeln frei.
 */
enum ApiScope: string
{
    case RideRead = 'ride:read';
    case CityRead = 'city:read';
    case CycleRead = 'cycle:read';
    case TrackRead = 'track:read';
    case PhotoRead = 'photo:read';
    case PostRead = 'post:read';
    case SocialNetworkRead = 'socialnetwork:read';
    case EstimateRead = 'estimate:read';
    case RideWrite = 'ride:write';
    case SubrideWrite = 'subride:write';
    case CityWrite = 'city:write';
    case CycleWrite = 'cycle:write';
    case SocialNetworkWrite = 'socialnetwork:write';
    case EstimateWrite = 'estimate:write';
    case PostWrite = 'post:write';
    case PhotoWrite = 'photo:write';
    case TrackWrite = 'track:write';

    public function isWrite(): bool
    {
        return str_ends_with($this->value, ':write');
    }

    public function label(): string
    {
        return match ($this) {
            self::RideRead => 'Touren (mit Fotopositionen und Social-Media-Profilen), Mini-Masses und Wetter lesen',
            self::CityRead => 'Städte (mit Social-Media-Profilen) und Treffpunkte lesen',
            self::CycleRead => 'Tourzyklen lesen',
            self::TrackRead => 'Tracks lesen',
            self::PhotoRead => 'Fotos lesen',
            self::PostRead => 'Beiträge lesen',
            self::SocialNetworkRead => 'Social-Media-Profile lesen',
            self::EstimateRead => 'Teilnehmerschätzungen lesen',
            self::RideWrite => 'Touren anlegen und ändern',
            self::SubrideWrite => 'Mini-Masses anlegen und ändern',
            self::CityWrite => 'Städte anlegen und ändern',
            self::CycleWrite => 'Tourzyklen anlegen, ändern und beenden',
            self::SocialNetworkWrite => 'Social-Media-Profile anlegen, ändern und abschalten',
            self::EstimateWrite => 'Eigene Teilnehmerschätzungen schreiben',
            self::PostWrite => 'Eigene Beiträge schreiben',
            self::PhotoWrite => 'Eigene Fotos ändern und löschen',
            self::TrackWrite => 'Eigene Tracks löschen',
        };
    }
}
