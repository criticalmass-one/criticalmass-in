<?php declare(strict_types=1);

namespace Tests\Command\Activity;

use App\Criticalmass\Activity\ActivityFileStorage;
use App\Entity\Activity;
use App\Entity\User;
use App\Enum\ActivitySport;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Criticalmass\Activity\ActivityTestFiles;

class ImportStravaExportCommandTest extends KernelTestCase
{
    private const string USER_EMAIL = 'testuser@criticalmass.in';

    private ?string $directory = null;

    protected function tearDown(): void
    {
        $manager = $this->manager();
        $storage = static::getContainer()->get(ActivityFileStorage::class);

        foreach ($manager->getRepository(Activity::class)->findBy(['source' => Activity::SOURCE_STRAVA_EXPORT]) as $activity) {
            $storage->delete($activity->getFilename());
            $manager->remove($activity);
        }

        $manager->flush();

        if (null !== $this->directory) {
            ActivityTestFiles::remove($this->directory);
        }

        parent::tearDown();
    }

    public function testImportsTheFilesOfAnExportOnce(): void
    {
        $this->directory = ActivityTestFiles::stravaExport([
            ['id' => '2001', 'name' => 'Abendradfahrt', 'type' => 'Radfahrt', 'file' => 'activities/2001.gpx', 'content' => ActivityTestFiles::gpx('2026-05-03 16:00:00', heartRate: true)],
            ['id' => '2002', 'name' => 'Mittagsspaziergang', 'type' => 'Spaziergang', 'file' => 'activities/2002.gpx.gz', 'content' => gzencode(ActivityTestFiles::gpx('2026-05-04 10:00:00'))],
            ['id' => '2003', 'name' => 'Krafttraining', 'type' => 'Gewichtstraining', 'file' => null],
            ['id' => '2004', 'name' => 'Kaputt', 'type' => 'Radfahrt', 'file' => 'activities/2004.gpx', 'content' => 'das ist kein GPX'],
        ]);

        $tester = $this->run_($this->directory);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('2004.gpx', $tester->getDisplay());

        $activities = $this->imported();
        $this->assertCount(2, $activities);

        $ride = $activities[2001];
        $this->assertSame(ActivitySport::RIDE, $ride->getSport());
        $this->assertSame('Abendradfahrt', $ride->getTitle());
        $this->assertSame('2026-05-03 16:00:00', $ride->getStartedAt()->format('Y-m-d H:i:s'));
        $this->assertEqualsWithDelta(5.0, $ride->getDistance(), 0.1);
        $this->assertSame(1800, $ride->getElapsedSeconds());
        $this->assertEqualsWithDelta(60.0, $ride->getElevationGain(), 3.0);
        $this->assertNotNull($ride->getAverageHeartRate());
        $this->assertNotEmpty($ride->getPolyline());
        $this->assertEqualsWithDelta(53.25, $ride->getStartLatitude(), 0.0001);

        $this->assertSame(ActivitySport::WALK, $activities[2002]->getSport());
        $this->assertNull($activities[2002]->getAverageHeartRate());

        $stored = static::getContainer()->get(ActivityFileStorage::class)->read($ride->getFilename());
        $this->assertStringContainsString('<trkpt', $stored);

        // Ein zweiter Lauf legt nichts doppelt an.
        $this->run_($this->directory);
        $this->assertCount(2, $this->imported());
    }

    public function testTheSameFileTwiceInOneBatchIsImportedOnce(): void
    {
        $content = ActivityTestFiles::gpx('2026-05-03 16:00:00');
        $this->directory = ActivityTestFiles::stravaExport([
            ['id' => '2001', 'name' => 'Abendradfahrt', 'type' => 'Radfahrt', 'file' => 'activities/2001.gpx', 'content' => $content],
            ['id' => '2002', 'name' => 'Abendradfahrt', 'type' => 'Radfahrt', 'file' => 'activities/2002.gpx', 'content' => $content],
        ]);

        $tester = $this->run_($this->directory);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame([2001], array_keys($this->imported()));
    }

    public function testPartsOfASplitActivityAreCutFromTheSharedFile(): void
    {
        // Eine halbe Stunde, bei Strava in zweimal 15 Minuten geteilt; beide Zeilen bringen die ganze Datei mit.
        $content = ActivityTestFiles::gpx('2026-05-03 16:00:00');
        $stats = ['elapsed' => 900, 'moving' => 880, 'meters' => 2400.0, 'max' => 5.0, 'average' => 2.7, 'elevation' => 11.0];
        $this->directory = ActivityTestFiles::stravaExport([
            ['id' => '2001', 'name' => 'Hinweg', 'type' => 'Radfahrt', 'file' => 'activities/2001.gpx', 'content' => $content, 'date' => '03.05.2026, 16:00:00', 'stats' => $stats],
            ['id' => '2002', 'name' => 'Rückweg', 'type' => 'Radfahrt', 'file' => 'activities/2002.gpx', 'content' => $content, 'date' => '03.05.2026, 16:15:30', 'stats' => $stats],
        ]);

        $tester = $this->run_($this->directory);
        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $activities = $this->imported();
        $this->assertCount(2, $activities);
        $this->assertSame('2026-05-03 16:15:30', $activities[2002]->getStartedAt()->format('Y-m-d H:i:s'));
        $this->assertSame(2.4, $activities[2001]->getDistance());
        $this->assertSame(880, $activities[2001]->getMovingSeconds());
        $this->assertSame(11.0, $activities[2001]->getElevationGain());

        $stored = static::getContainer()->get(ActivityFileStorage::class)->read($activities[2001]->getFilename());
        $this->assertSame(31, substr_count($stored, '<trkpt'));

        $this->run_($this->directory);
        $this->assertCount(2, $this->imported());
    }

    public function testAWindowThatDoesNotFitTheFileIsIgnored(): void
    {
        // Die Liste nennt die ganze Strecke, aber nur die halbe Dauer.
        $stats = ['elapsed' => 900, 'moving' => 1700, 'meters' => 5000.0, 'max' => 5.0, 'average' => 2.9, 'elevation' => 60.0];
        $this->directory = ActivityTestFiles::stravaExport([
            ['id' => '2001', 'name' => 'Abendradfahrt', 'type' => 'Radfahrt', 'file' => 'activities/2001.gpx', 'content' => ActivityTestFiles::gpx('2026-05-03 16:00:00'), 'date' => '03.05.2026, 16:00:00', 'stats' => $stats],
        ]);

        $this->run_($this->directory);

        $stored = static::getContainer()->get(ActivityFileStorage::class)->read($this->imported()[2001]->getFilename());
        $this->assertSame(61, substr_count($stored, '<trkpt'));
    }

    public function testDryRunWritesNothing(): void
    {
        $this->directory = ActivityTestFiles::stravaExport([
            ['id' => '2101', 'name' => 'Abendradfahrt', 'type' => 'Radfahrt', 'file' => 'activities/2101.gpx', 'content' => ActivityTestFiles::gpx()],
        ]);

        $tester = $this->run_($this->directory, ['--dry-run' => true]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertCount(0, $this->imported());
    }

    public function testAnUnknownAccountFails(): void
    {
        $this->directory = ActivityTestFiles::stravaExport([]);

        $tester = $this->run_($this->directory, ['user' => 'niemand@example.org']);

        $this->assertSame(1, $tester->getStatusCode());
    }

    /**
     * @param array<string, mixed> $input
     */
    private function run_(string $directory, array $input = []): CommandTester
    {
        $tester = new CommandTester((new Application(static::bootKernel()))->find('criticalmass:activities:import-strava-export'));
        $tester->execute($input + ['user' => self::USER_EMAIL, 'directory' => $directory]);

        return $tester;
    }

    /**
     * @return array<int|string, Activity> nach Strava-Nummer
     */
    private function imported(): array
    {
        $manager = $this->manager();
        $manager->clear();

        $user = $manager->getRepository(User::class)->findOneBy(['email' => self::USER_EMAIL]);
        $activities = [];

        foreach ($manager->getRepository(Activity::class)->findBy(['user' => $user, 'source' => Activity::SOURCE_STRAVA_EXPORT]) as $activity) {
            $activities[(string) $activity->getExternalId()] = $activity;
        }

        return $activities;
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
