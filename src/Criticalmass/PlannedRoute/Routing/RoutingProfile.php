<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

/**
 * Die Profile, nach denen der Routing-Dienst einen Abschnitt rechnen darf. Der Wert ist der
 * Dateiname des Profils bei BRouter (ohne `.brf`) und steht so in `planned_route.profile`.
 *
 * Angeboten werden nur Fahrradprofile, die BRouter selbst mitliefert (`misc/profiles2`,
 * geprüft an Version 1.7.11) — ein Name von hier muss also nie erst auf den Server kopiert
 * werden. Alles andere lehnt der Abschnitts-Endpunkt ab: Der Name geht in die Anfrage an
 * den Dienst, und der löst unbekannte Namen als Pfad auf.
 *
 * `shortest` liefert BRouter ebenfalls mit, es steht aber bewusst nicht in dieser Liste: Es
 * ist kein Rad, sondern eine Streckenführung (`RoutingPreference::Shortest`), und ersetzt
 * dort das gewählte Profil.
 */
enum RoutingProfile: string
{
    case Trekking = 'trekking';
    case Fastbike = 'fastbike';
    case FastbikeLowTraffic = 'fastbike-verylowtraffic';
    case Gravel = 'gravel';
    case Mountainbike = 'mtb';

    /** Womit der Editor anfängt und was für Routen ohne Angabe gilt. */
    public const self DEFAULT = self::Trekking;

    public function label(): string
    {
        return match ($this) {
            self::Trekking => 'Tourenrad',
            self::Fastbike => 'Rennrad',
            self::FastbikeLowTraffic => 'Rennrad, wenig Verkehr',
            self::Gravel => 'Gravelbike',
            self::Mountainbike => 'Mountainbike',
        };
    }

    /**
     * Für die Auswahl im Formular: Bezeichnung => Wert.
     *
     * @return array<string, string>
     */
    public static function choices(): array
    {
        $choices = [];

        foreach (self::cases() as $profile) {
            $choices[$profile->label()] = $profile->value;
        }

        return $choices;
    }
}
