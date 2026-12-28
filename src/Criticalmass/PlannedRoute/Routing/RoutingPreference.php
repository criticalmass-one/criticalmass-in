<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

/**
 * Die Streckenführung: wonach der Routing-Dienst einen Abschnitt neben dem Radprofil
 * ausrichtet. Der Wert steht so in `planned_route.preference`.
 *
 * Was daraus an BRouter geht, steht fest in dieser Klasse und stammt nie aus einer Anfrage:
 * Der Dienst beantwortet einen Parameter, den das Profil nicht kennt, still mit der
 * Standardroute und einen mit falschem Typ mit 500 ohne Text (gemessen an Version 1.7.11).
 *
 * - „Kürzeste Strecke“ ersetzt das Radprofil durch `shortest`; das Radprofil wirkt dort nicht.
 * - „Angenehmste Strecke“ und „Wenig Höhenmeter“ überschreiben Variablen des Radprofils,
 *   je als `profile:<name>=<wert>`. Wahrheitswerte gehen nur als `1`.
 * - „Viele Höhenmeter“ kann BRouter nicht direkt: Gefragt werden die Alternativen 0 bis 3,
 *   und der Client nimmt die mit dem größten Anstieg (`BRouterClient`).
 */
enum RoutingPreference: string
{
    case Balanced = 'balanced';
    case Shortest = 'shortest';
    case Comfortable = 'comfortable';
    case Flat = 'flat';
    case Hilly = 'hilly';

    /** Womit der Editor anfängt und was für Routen und Anfragen ohne Angabe gilt. */
    public const self DEFAULT = self::Balanced;

    /** Der Name des Profils, das BRouter für die kürzeste Strecke mitliefert. */
    private const string SHORTEST_PROFILE = 'shortest';

    public function label(): string
    {
        return match ($this) {
            self::Balanced => 'Ausgewogen',
            self::Shortest => 'Kürzeste Strecke',
            self::Comfortable => 'Angenehmste Strecke',
            self::Flat => 'Wenig Höhenmeter',
            self::Hilly => 'Viele Höhenmeter',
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

        foreach (self::cases() as $preference) {
            $choices[$preference->label()] = $preference->value;
        }

        return $choices;
    }

    /**
     * Der Name, der als `profile` an BRouter geht.
     */
    public function brouterProfile(RoutingProfile $profile): string
    {
        return self::Shortest === $this ? self::SHORTEST_PROFILE : $profile->value;
    }

    /**
     * Die Variablen des Radprofils, die diese Streckenführung überschreibt: Name => Wert.
     * Jede gibt es im jeweiligen Profil im globalen Kontext; im `gravel` stehen die
     * Höhenkosten im Weg-Kontext, `uphillcost` darf dort nie mitgehen (500).
     *
     * @return array<string, string>
     */
    public function parameters(RoutingProfile $profile): array
    {
        return match ($this) {
            self::Balanced, self::Shortest, self::Hilly => [],
            self::Comfortable => match ($profile) {
                RoutingProfile::Trekking => ['avoid_unsafe' => '1', 'consider_traffic' => '1', 'consider_noise' => '1'],
                RoutingProfile::Fastbike => ['consider_traffic' => '1', 'consider_noise' => '1'],
                RoutingProfile::FastbikeLowTraffic => ['consider_noise' => '1'],
                RoutingProfile::Gravel => ['prefer_cycle_routes' => '1', 'consider_traffic_estimate' => '1', 'avoid_noise' => '1'],
                RoutingProfile::Mountainbike => ['avoid_unsafe' => '1', 'cycleroutes_pref' => '1'],
            },
            self::Flat => match ($profile) {
                RoutingProfile::Trekking, RoutingProfile::Fastbike, RoutingProfile::FastbikeLowTraffic => [
                    'uphillcost' => '200',
                    'downhillcost' => '200',
                    'uphillcutoff' => '0.5',
                    'downhillcutoff' => '0.5',
                ],
                RoutingProfile::Gravel => ['consider_elevation' => '1'],
                RoutingProfile::Mountainbike => ['uphillcost' => '200', 'downhillcost' => '200'],
            },
        };
    }

    /**
     * Variablen für einen zweiten Versuch, wenn die erste Rechnung keinen Weg findet; leer
     * heißt: kein zweiter Versuch. `mtb.brf` verbietet Treppen (`allow_steps 0`) und findet
     * deshalb an manchen Stellen nichts, wo die anderen Profile rechnen. `trekking` und die
     * `fastbike`-Profile erlauben Treppen schon, `gravel` und `shortest` kennen die Variable
     * nicht — dort wäre der Versuch dieselbe Rechnung noch einmal.
     *
     * @return array<string, string>
     */
    public function fallbackParameters(RoutingProfile $profile): array
    {
        return self::Shortest !== $this && RoutingProfile::Mountainbike === $profile ? ['allow_steps' => '1'] : [];
    }

    /**
     * So viele Kandidaten rechnet der Dienst je Abschnitt höchstens (`alternativeidx` ab 0;
     * der Client lässt aus, was nicht in die Frist passt). Mehr als
     * vier kennt BRouter nicht.
     */
    public function alternatives(): int
    {
        return self::Hilly === $this ? 4 : 1;
    }

    /**
     * So viele Abschnitte nimmt ein Aufruf. Bei „Viele Höhenmeter“ ist ein Abschnitt schon
     * ein ganzer Schub von Anfragen und bekommt die Frist des Aufrufs für sich.
     */
    public function maxSegments(): int
    {
        return self::Hilly === $this ? 1 : SegmentRequestParser::MAX_SEGMENTS;
    }
}
