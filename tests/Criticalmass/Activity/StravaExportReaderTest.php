<?php declare(strict_types=1);

namespace Tests\Criticalmass\Activity;

use App\Criticalmass\Activity\StravaExport\StravaExportReader;
use App\Enum\ActivitySport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StravaExportReaderTest extends TestCase
{
    private ?string $directory = null;

    protected function tearDown(): void
    {
        if (null !== $this->directory) {
            ActivityTestFiles::remove($this->directory);
        }
    }

    public function testReadsRowsOfAGermanExport(): void
    {
        $this->directory = ActivityTestFiles::stravaExport([
            ['id' => '1001', 'name' => 'Abendradfahrt', 'type' => 'Radfahrt', 'file' => 'activities/1001.gpx', 'content' => 'x'],
            ['id' => '1002', 'name' => 'Krafttraining', 'type' => 'Gewichtstraining', 'file' => null],
            ['id' => '1003', 'name' => 'Spaziergang, mit Komma', 'type' => 'Spaziergang', 'file' => 'activities/1003.fit.gz'],
        ]);

        $entries = iterator_to_array((new StravaExportReader())->read($this->directory), false);

        $this->assertCount(3, $entries);
        $this->assertSame('1001', $entries[0]->activityId);
        $this->assertSame('Abendradfahrt', $entries[0]->title);
        $this->assertSame('Radfahrt', $entries[0]->sport);
        $this->assertSame($this->directory . '/activities/1001.gpx', $entries[0]->filePath);
        $this->assertNull($entries[1]->filePath, 'Aktivität ohne Aufzeichnung');
        $this->assertSame('Spaziergang, mit Komma', $entries[2]->title);
        $this->assertNull($entries[2]->filePath, 'In der Liste genannt, im Export aber nicht vorhanden');
    }

    public function testReadsWindowAndNumbers(): void
    {
        $stats = ['elapsed' => 600, 'moving' => 540, 'meters' => 3000.0, 'max' => 10.0, 'average' => 5.5, 'elevation' => 12.5];
        $this->directory = ActivityTestFiles::stravaExport([
            ['id' => '1', 'name' => 'a', 'type' => 'Radfahrt', 'file' => null, 'date' => '03.05.2026, 16:00:00', 'stats' => $stats],
            ['id' => '2', 'name' => 'b', 'type' => 'Ride', 'file' => null, 'date' => "May 3, 2026, 4:00:00\u{202f}PM", 'stats' => $stats],
            ['id' => '3', 'name' => 'c', 'type' => 'Radfahrt', 'file' => null],
        ]);

        [$german, $english, $unreadable] = iterator_to_array((new StravaExportReader())->read($this->directory), false);
        $start = (new \DateTime('2026-05-03 16:00:00 UTC'))->getTimestamp();

        $this->assertSame([$start, $start + 600], [$german->window?->start, $german->window?->end]);
        $this->assertEquals($german->window, $english->window);
        $this->assertSame(3.0, $german->numbers->distance);
        $this->assertSame(540, $german->numbers->movingSeconds);
        $this->assertSame(12.5, $german->numbers->elevationGain);
        $this->assertEqualsWithDelta(36.0, $german->numbers->maxSpeed, 0.001);
        $this->assertNull($unreadable->window);
        $this->assertNull($unreadable->numbers->distance);
    }

    public function testADirectoryWithoutTheListIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        iterator_to_array((new StravaExportReader())->read(sys_get_temp_dir() . '/kein-export-' . uniqid()));
    }

    #[DataProvider('sportLabels')]
    public function testSportLabelsOfBothLanguagesAreRecognised(?string $label, ActivitySport $expected): void
    {
        $this->assertSame($expected, ActivitySport::fromLabel($label));
    }

    /**
     * @return iterable<array{?string, ActivitySport}>
     */
    public static function sportLabels(): iterable
    {
        yield ['Radfahrt', ActivitySport::RIDE];
        yield ['Ride', ActivitySport::RIDE];
        yield ['cycling', ActivitySport::RIDE];
        yield ['E-Bike-Fahrt', ActivitySport::EBIKE_RIDE];
        yield ['Spaziergang', ActivitySport::WALK];
        yield [' Wanderung ', ActivitySport::HIKE];
        yield ['Running', ActivitySport::RUN];
        yield ['Gewichtstraining', ActivitySport::OTHER];
        yield [null, ActivitySport::OTHER];
    }
}
