<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\Routing\RoutingPreference;
use App\Criticalmass\PlannedRoute\Routing\RoutingProfile;
use App\Criticalmass\PlannedRoute\Routing\SegmentRequestParser;
use PHPUnit\Framework\TestCase;

class RoutingPreferenceTest extends TestCase
{
    public function testEveryPreferenceHasALabelAndFitsTheColumn(): void
    {
        $this->assertSame(RoutingPreference::Balanced, RoutingPreference::DEFAULT);
        $this->assertSame(['balanced', 'shortest', 'comfortable', 'flat', 'hilly'], array_column(RoutingPreference::cases(), 'value'));

        foreach (RoutingPreference::cases() as $preference) {
            // planned_route.preference ist 16 Zeichen breit.
            $this->assertLessThanOrEqual(16, strlen($preference->value));
            $this->assertMatchesRegularExpression('/^[a-z]+$/', $preference->value);
        }

        // In dieser Reihenfolge stehen sie in der Auswahl.
        $this->assertSame([
            'Ausgewogen' => 'balanced',
            'Kürzeste Strecke' => 'shortest',
            'Angenehmste Strecke' => 'comfortable',
            'Wenig Höhenmeter' => 'flat',
            'Viele Höhenmeter' => 'hilly',
        ], RoutingPreference::choices());
    }

    public function testOnlyTheShortestWayReplacesTheBikeProfile(): void
    {
        foreach (RoutingProfile::cases() as $profile) {
            foreach (RoutingPreference::cases() as $preference) {
                $this->assertSame(
                    RoutingPreference::Shortest === $preference ? 'shortest' : $profile->value,
                    $preference->brouterProfile($profile),
                    $preference->value . ' / ' . $profile->value,
                );
            }
        }

        // Das Profil des Dienstes steht bewusst nicht unter den Radprofilen.
        $this->assertNotContains('shortest', array_map(static fn (RoutingProfile $profile): string => $profile->value, RoutingProfile::cases()));
    }

    public function testTheParametersAreAFixedTablePerProfile(): void
    {
        $costs = ['uphillcost' => '200', 'downhillcost' => '200', 'uphillcutoff' => '0.5', 'downhillcutoff' => '0.5'];

        $expected = [
            'balanced' => ['trekking' => [], 'fastbike' => [], 'fastbike-verylowtraffic' => [], 'gravel' => [], 'mtb' => []],
            'shortest' => ['trekking' => [], 'fastbike' => [], 'fastbike-verylowtraffic' => [], 'gravel' => [], 'mtb' => []],
            'comfortable' => [
                'trekking' => ['avoid_unsafe' => '1', 'consider_traffic' => '1', 'consider_noise' => '1'],
                'fastbike' => ['consider_traffic' => '1', 'consider_noise' => '1'],
                'fastbike-verylowtraffic' => ['consider_noise' => '1'],
                'gravel' => ['prefer_cycle_routes' => '1', 'consider_traffic_estimate' => '1', 'avoid_noise' => '1'],
                'mtb' => ['avoid_unsafe' => '1', 'cycleroutes_pref' => '1'],
            ],
            'flat' => [
                'trekking' => $costs,
                'fastbike' => $costs,
                'fastbike-verylowtraffic' => $costs,
                // Im gravel stehen die Höhenkosten im Weg-Kontext: Mit `uphillcost` antwortet der Dienst 500.
                'gravel' => ['consider_elevation' => '1'],
                'mtb' => ['uphillcost' => '200', 'downhillcost' => '200'],
            ],
            'hilly' => ['trekking' => [], 'fastbike' => [], 'fastbike-verylowtraffic' => [], 'gravel' => [], 'mtb' => []],
        ];

        $actual = [];

        foreach (RoutingPreference::cases() as $preference) {
            foreach (RoutingProfile::cases() as $profile) {
                $actual[$preference->value][$profile->value] = $preference->parameters($profile);
            }
        }

        $this->assertSame($expected, $actual);
        $this->assertArrayNotHasKey('uphillcost', RoutingPreference::Flat->parameters(RoutingProfile::Gravel));
        $this->assertArrayNotHasKey('downhillcost', RoutingPreference::Flat->parameters(RoutingProfile::Gravel));
    }

    public function testNamesAndValuesAreSafeInAnAddress(): void
    {
        foreach (RoutingPreference::cases() as $preference) {
            foreach (RoutingProfile::cases() as $profile) {
                foreach ([...$preference->parameters($profile), ...$preference->fallbackParameters($profile)] as $name => $value) {
                    $this->assertMatchesRegularExpression('/^[a-z_]+$/', $name);
                    // Wahrheitswerte nur als 1: `true` beantwortet der Dienst mit 500.
                    $this->assertMatchesRegularExpression('/^[0-9.]+$/', $value);
                }
            }
        }
    }

    public function testOnlyMountainbikeGetsASecondAttemptWithSteps(): void
    {
        // Nur `mtb.brf` verbietet Treppen; bei der kürzesten Strecke rechnet `shortest.brf`.
        $expected = [];
        $actual = [];

        foreach (RoutingPreference::cases() as $preference) {
            foreach (RoutingProfile::cases() as $profile) {
                $expected[$preference->value][$profile->value] = [];
                $actual[$preference->value][$profile->value] = $preference->fallbackParameters($profile);
            }
        }

        foreach (['balanced', 'comfortable', 'flat', 'hilly'] as $preference) {
            $expected[$preference]['mtb'] = ['allow_steps' => '1'];
        }

        $this->assertSame($expected, $actual);

        // Der zweite Versuch überschreibt keine Variable des ersten.
        foreach (RoutingPreference::cases() as $preference) {
            $this->assertArrayNotHasKey('allow_steps', $preference->parameters(RoutingProfile::Mountainbike));
        }
    }

    public function testOnlyManyMetersOfClimbAskForAlternativesAndTakeOneSegmentPerCall(): void
    {
        foreach (RoutingPreference::cases() as $preference) {
            $hilly = RoutingPreference::Hilly === $preference;

            $this->assertSame($hilly ? 4 : 1, $preference->alternatives(), $preference->value);
            $this->assertSame($hilly ? 1 : SegmentRequestParser::MAX_SEGMENTS, $preference->maxSegments(), $preference->value);
        }

        $this->assertSame(8, RoutingPreference::Balanced->maxSegments());
    }
}
