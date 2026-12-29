<?php declare(strict_types=1);

namespace App\OAuth2;

/**
 * Kanonische Liste der OAuth2-/MCP-Scopes. Single Source of Truth für die
 * Discovery-Metadaten, die Dynamic Client Registration und die MCP-Tools.
 *
 * Muss mit `league_oauth2_server.scopes.available` in
 * config/packages/league_oauth2_server.yaml übereinstimmen
 * (abgesichert durch OAuthScopeTest).
 */
enum OAuthScope: string
{
    case RideRead = 'ride:read';
    case CityRead = 'city:read';
    case TrackRead = 'track:read';
    case PhotoRead = 'photo:read';
    case PostRead = 'post:read';
    case EstimateRead = 'estimate:read';
    case TrackWrite = 'track:write';
    case ParticipationWrite = 'participation:write';
    case EstimateWrite = 'estimate:write';
    case WeatherWrite = 'weather:write';
    case RideWrite = 'ride:write';
    case CityWrite = 'city:write';
    case CycleWrite = 'cycle:write';
    case SocialNetworkWrite = 'socialnetwork:write';
    case ActivityWrite = 'activity:write';
    case LocationWrite = 'location:write';
    case SubrideWrite = 'subride:write';
    case PostWrite = 'post:write';
    case PhotoWrite = 'photo:write';

    public function label(): string
    {
        return match ($this) {
            self::RideRead => 'Termine und Rides lesen',
            self::CityRead => 'Städte, Orte und Cycles lesen',
            self::TrackRead => 'Tracks lesen',
            self::PhotoRead => 'Fotos lesen',
            self::PostRead => 'Forenbeiträge lesen',
            self::EstimateRead => 'Teilnehmerschätzungen lesen',
            self::TrackWrite => 'Tracks löschen, auch fremde',
            self::ParticipationWrite => 'Eigene Teilnahme an Rides melden und ändern',
            self::EstimateWrite => 'Teilnehmerzahlen schätzen und Schätzungen ändern, auch fremde',
            self::WeatherWrite => 'Wetterdaten zu Rides anlegen und ändern',
            self::RideWrite => 'Rides anlegen, ändern und abschalten, auch fremde',
            self::CityWrite => 'Städte anlegen, ändern und abschalten',
            self::CycleWrite => 'Termin-Zyklen anlegen, ändern und beenden',
            self::SocialNetworkWrite => 'Social-Network-Profile anlegen, ändern und abschalten, auch fremde',
            self::ActivityWrite => 'Aktivitäts-Scores von Städten festlegen',
            self::LocationWrite => 'Treffpunkte (Locations) anlegen und ändern',
            self::SubrideWrite => 'Subrides (Anfahrten) anlegen und ändern, auch fremde',
            self::PostWrite => 'Beiträge schreiben, ändern und zurückziehen, auch fremde',
            self::PhotoWrite => 'Fotos ändern, ausblenden und löschen, auch fremde',
        };
    }

    public function isWrite(): bool
    {
        return str_ends_with($this->value, ':write');
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $scope): string => $scope->value, self::cases());
    }

    /**
     * Filtert eine angefragte Scope-Liste auf die bekannten Scopes.
     *
     * @param list<string> $requested
     *
     * @return list<string>
     */
    public static function filterKnown(array $requested): array
    {
        return array_values(array_intersect($requested, self::values()));
    }
}
