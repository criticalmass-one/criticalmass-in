<?php declare(strict_types=1);

namespace Tests\Criticalmass\TrackAnalysis;

use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Criticalmass\TrackAnalysis\TrackAnalysisProvider;
use App\Entity\Track;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Auswertungen von Tracks stehen in ihrem eigenen Speicher, nicht im allgemeinen Cache. */
final class TrackAnalysisCacheTest extends KernelTestCase
{
    public function testAnalysesUseTheirOwnPool(): void
    {
        self::bootKernel();

        $gpxService = $this->createStub(GpxServiceInterface::class);
        $gpxService->method('getPoints')->willReturn([]);
        static::getContainer()->set(GpxServiceInterface::class, $gpxService);

        $track = (new Track())->setTrackFilename('test.gpx');
        (new \ReflectionProperty(Track::class, 'id'))->setValue($track, 987654321);

        static::getContainer()->get(TrackAnalysisProvider::class)->analyze($track);

        $key = 'track_analysis_1_987654321_0_0_0';
        self::assertTrue(static::getContainer()->get('cache.track_analysis')->hasItem($key));
        self::assertFalse(static::getContainer()->get('cache.app')->hasItem($key));
    }
}
