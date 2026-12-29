<?php declare(strict_types=1);

namespace Tests\Criticalmass\PlannedRoute\Routing;

use App\Criticalmass\PlannedRoute\Routing\RoutingPreference;
use App\Criticalmass\PlannedRoute\Routing\RoutingProfile;
use App\Criticalmass\PlannedRoute\Routing\SegmentRequestException;
use App\Criticalmass\PlannedRoute\Routing\SegmentRequestParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SegmentRequestParserTest extends TestCase
{
    public function testAUsableRequestIsRead(): void
    {
        $batch = (new SegmentRequestParser())->parse((string) json_encode([
            'profile' => 'trekking',
            'segments' => [
                ['from' => [53.25, 10.41], 'to' => [53.26, 10.42]],
                ['from' => [53.26, 10.42], 'to' => [53, 10]],
            ],
        ]));

        $this->assertSame('trekking', $batch->profile);
        $this->assertCount(2, $batch->segments);
        $this->assertSame(53.25, $batch->segments[0]->from->latitude);
        $this->assertSame(10.42, $batch->segments[0]->to->longitude);
        $this->assertSame(53.0, $batch->segments[1]->to->latitude);
        $this->assertNull($batch->segments[0]->from->elevation);
        // Ein Editor von vor der Streckenführung schickt keine: Dann gilt der Standard.
        $this->assertSame(RoutingPreference::Balanced, $batch->preference);
    }

    public function testEveryPreferenceIsAccepted(): void
    {
        $parser = new SegmentRequestParser();

        foreach (RoutingPreference::cases() as $preference) {
            $batch = $parser->parse((string) json_encode(['profile' => 'gravel', 'preference' => $preference->value, 'segments' => [['from' => [53.25, 10.41], 'to' => [53.26, 10.42]]]]));

            $this->assertSame($preference, $batch->preference);
            $this->assertSame('gravel', $batch->profile);
        }
    }

    public function testManyMetersOfClimbTakeOneSegmentPerCall(): void
    {
        $segment = ['from' => [53.25, 10.41], 'to' => [53.26, 10.42]];
        $parser = new SegmentRequestParser();

        $this->assertCount(1, $parser->parse((string) json_encode(['profile' => 'trekking', 'preference' => 'hilly', 'segments' => [$segment]]))->segments);
        // Jede andere Streckenführung nimmt weiter acht.
        $this->assertCount(8, $parser->parse((string) json_encode(['profile' => 'trekking', 'preference' => 'flat', 'segments' => array_fill(0, 8, $segment)]))->segments);

        $this->expectException(SegmentRequestException::class);
        $parser->parse((string) json_encode(['profile' => 'trekking', 'preference' => 'hilly', 'segments' => [$segment, $segment]]));
    }

    public function testEightSegmentsAreTheMost(): void
    {
        $segment = ['from' => [53.25, 10.41], 'to' => [53.26, 10.42]];
        $parser = new SegmentRequestParser();

        $this->assertCount(8, $parser->parse((string) json_encode(['profile' => 'fastbike', 'segments' => array_fill(0, 8, $segment)]))->segments);

        $this->expectException(SegmentRequestException::class);
        $parser->parse((string) json_encode(['profile' => 'fastbike', 'segments' => array_fill(0, 9, $segment)]));
    }

    public function testFiftyKilometersAsTheCrowFliesAreTheMost(): void
    {
        $parser = new SegmentRequestParser();

        // 0,44 Grad Breite sind knapp 49 km, 0,46 Grad gut 51 km.
        $this->assertCount(1, $parser->parse('{"profile": "trekking", "segments": [{"from": [53.0, 10.0], "to": [53.44, 10.0]}]}')->segments);

        $this->expectException(SegmentRequestException::class);
        $parser->parse('{"profile": "trekking", "segments": [{"from": [53.0, 10.0], "to": [53.46, 10.0]}]}');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejected(): iterable
    {
        $segment = '{"from": [53.25, 10.41], "to": [53.26, 10.42]}';

        yield 'leer' => [''];
        yield 'kein JSON' => ['profile=trekking'];
        yield 'keine Abschnitte' => ['{"profile": "trekking", "segments": []}'];
        yield 'Abschnitte fehlen' => ['{"profile": "trekking"}'];
        yield 'Abschnitte als Objekt' => ['{"profile": "trekking", "segments": {"a": ' . $segment . '}}'];
        yield 'Profil fehlt' => ['{"segments": [' . $segment . ']}'];
        yield 'unbekanntes Profil' => ['{"profile": "car-fast", "segments": [' . $segment . ']}'];
        yield 'Profil, das BRouter kennt, aber nicht fürs Rad' => ['{"profile": "car-vario", "segments": [' . $segment . ']}'];
        yield 'hochgeladenes Profil' => ['{"profile": "custom_1400767688382", "segments": [' . $segment . ']}'];
        yield 'Profil als Pfad' => ['{"profile": "../trekking", "segments": [' . $segment . ']}'];
        yield 'Profil als Zahl' => ['{"profile": 1, "segments": [' . $segment . ']}'];
        yield 'unbekannte Streckenführung' => ['{"profile": "trekking", "preference": "scenic", "segments": [' . $segment . ']}'];
        yield 'Streckenführung in anderer Schreibweise' => ['{"profile": "trekking", "preference": "Flat", "segments": [' . $segment . ']}'];
        yield 'Streckenführung als Parameter des Dienstes' => ['{"profile": "trekking", "preference": "profile:uphillcost=200", "segments": [' . $segment . ']}'];
        yield 'Streckenführung leer' => ['{"profile": "trekking", "preference": "", "segments": [' . $segment . ']}'];
        yield 'Streckenführung als Zahl' => ['{"profile": "trekking", "preference": 1, "segments": [' . $segment . ']}'];
        yield 'Streckenführung als null' => ['{"profile": "trekking", "preference": null, "segments": [' . $segment . ']}'];
        yield 'Streckenführung als Liste' => ['{"profile": "trekking", "preference": ["flat"], "segments": [' . $segment . ']}'];
        yield 'viele Höhenmeter mit zwei Abschnitten' => ['{"profile": "trekking", "preference": "hilly", "segments": [' . $segment . ', ' . $segment . ']}'];
        yield 'kürzeste Strecke als Profil' => ['{"profile": "shortest", "segments": [' . $segment . ']}'];
        yield 'Abschnitt als Zahl' => ['{"profile": "trekking", "segments": [7]}'];
        yield 'Ziel fehlt' => ['{"profile": "trekking", "segments": [{"from": [53.25, 10.41]}]}'];
        yield 'Punkt mit drei Werten' => ['{"profile": "trekking", "segments": [{"from": [53.25, 10.41, 5], "to": [53.26, 10.42]}]}'];
        yield 'Punkt als Objekt' => ['{"profile": "trekking", "segments": [{"from": {"lat": 53.25, "lon": 10.41}, "to": [53.26, 10.42]}]}'];
        yield 'Koordinate als Text' => ['{"profile": "trekking", "segments": [{"from": ["53.25", "10.41"], "to": [53.26, 10.42]}]}'];
        yield 'Breite außerhalb der Erde' => ['{"profile": "trekking", "segments": [{"from": [90.5, 10.41], "to": [90.4, 10.42]}]}'];
        yield 'Länge außerhalb der Erde' => ['{"profile": "trekking", "segments": [{"from": [53.25, 180.5], "to": [53.25, 180.4]}]}'];
        yield 'Start auf 0/0' => ['{"profile": "trekking", "segments": [{"from": [0, 0], "to": [0.1, 0.1]}]}'];
        yield 'Ziel auf 0/0' => ['{"profile": "trekking", "segments": [{"from": [0.1, 0.1], "to": [0.0, 0.0]}]}'];
        yield 'zu lang' => ['{"profile": "trekking", "segments": [' . $segment . ', {"from": [53.25, 10.41], "to": [48.78, 9.18]}]}'];
        yield 'zu groß' => ['{"profile": "trekking", "segments": [' . $segment . '], "ballast": "' . str_repeat('x', SegmentRequestParser::MAX_LENGTH) . '"}'];
    }

    #[DataProvider('rejected')]
    public function testUnusableRequestsAreRejectedWithoutRepeatingThem(string $json): void
    {
        try {
            (new SegmentRequestParser())->parse($json);
            $this->fail('Die Anfrage hätte abgelehnt werden müssen.');
        } catch (SegmentRequestException $exception) {
            // Die Meldung kann im Log landen und darf nichts aus der Anfrage wiederholen.
            $this->assertSame('', $exception->getMessage());
        }
    }

    public function testEveryOfferedProfileIsAccepted(): void
    {
        $parser = new SegmentRequestParser();

        foreach (RoutingProfile::cases() as $profile) {
            $batch = $parser->parse((string) json_encode(['profile' => $profile->value, 'segments' => [['from' => [53.25, 10.41], 'to' => [53.26, 10.42]]]]));

            $this->assertSame($profile->value, $batch->profile);
        }
    }
}
