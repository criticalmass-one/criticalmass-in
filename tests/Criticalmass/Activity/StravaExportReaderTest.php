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
