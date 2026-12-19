<?php declare(strict_types=1);

namespace App\Security\ApiToken;

/**
 * Rechte, die ein API-Token bekommen kann. Jedes gibt ein Administrator
 * einzeln frei.
 */
enum ApiScope: string
{
    case TrackRead = 'track:read';
    case PhotoRead = 'photo:read';
    case PostRead = 'post:read';
    case SocialNetworkRead = 'socialnetwork:read';
    case EstimateRead = 'estimate:read';

    public function label(): string
    {
        return match ($this) {
            self::TrackRead => 'Tracks lesen',
            self::PhotoRead => 'Fotos lesen',
            self::PostRead => 'Beiträge lesen',
            self::SocialNetworkRead => 'Social-Media-Profile lesen',
            self::EstimateRead => 'Teilnehmerschätzungen lesen',
        };
    }
}
