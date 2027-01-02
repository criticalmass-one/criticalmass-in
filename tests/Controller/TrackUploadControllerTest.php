<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\Track;
use App\Event\Track\TrackUploadedEvent;
use App\Criticalmass\Geo\TrackFile\TrackFileLimits;
use Tests\Criticalmass\Geo\FitService\FitFileBuilder;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Form;

class TrackUploadControllerTest extends AbstractControllerTestCase
{
    private function getPastRideForCity(string $citySlug): ?Ride
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em->getRepository(Ride::class)
            ->createQueryBuilder('r')
            ->join('r.city', 'c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :citySlug')
            ->andWhere('r.dateTime < :now')
            ->setParameter('citySlug', $citySlug)
            ->setParameter('now', new \DateTime())
            ->orderBy('r.dateTime', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function buildRideUrl(Ride $ride): string
    {
        return sprintf('/%s/%s', $ride->getCity()->getMainSlugString(), $ride->getDateTime()->format('Y-m-d'));
    }

    private function uploadFileToForm(Form $form, string $filePath): void
    {
        /** @var FileFormField $fileField */
        $fileField = $form['form[trackFile][file]'];
        $fileField->upload($filePath);
    }

    private function generateGpxFile(float $startLat, float $startLon, string $startTime, int $pointCount = 60, float $radius = 0.01): string
    {
        $gpx = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $gpx .= '<gpx version="1.1" creator="test">' . "\n";
        $gpx .= '<trk><name>Test Track</name><trkseg>' . "\n";

        $dateTime = new \DateTime($startTime);

        for ($i = 0; $i < $pointCount; $i++) {
            $angle = 2 * M_PI * $i / $pointCount;
            $lat = $startLat + sin($angle) * $radius;
            $lon = $startLon + cos($angle) * $radius;

            $gpx .= sprintf(
                '<trkpt lat="%.6f" lon="%.6f"><time>%s</time></trkpt>' . "\n",
                $lat,
                $lon,
                $dateTime->format('Y-m-d\TH:i:s\Z')
            );

            $dateTime->modify('+2 minutes');
        }

        $gpx .= '</trkseg></trk></gpx>';

        $tmpFile = tempnam(sys_get_temp_dir(), 'gpx_test_');
        file_put_contents($tmpFile, $gpx);

        return $tmpFile;
    }

    public function testTrackUploadFormAccessible(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testTrackUploadRedirectsWithoutLogin(): void
    {
        $client = static::createClient();

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testTrackUploadRedirectsAfterSubmission(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $gpxFile = $this->generateGpxFile(53.55, 9.99, '2024-06-01T19:00:00Z');

        try {
            $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');

            $form = $crawler->selectButton('Track hochladen')->form();
            $this->uploadFileToForm($form, $gpxFile);

            $client->submit($form);

            $this->assertEquals(302, $client->getResponse()->getStatusCode());
        } finally {
            @unlink($gpxFile);
        }
    }

    private function countTracksForRide(int $rideId): int
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        return (int) $em->getRepository(Track::class)->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.ride = :rideId')
            ->setParameter('rideId', $rideId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function getNewestTrackForRide(int $rideId): ?Track
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em->getRepository(Track::class)->createQueryBuilder('t')
            ->where('t.ride = :rideId')
            ->setParameter('rideId', $rideId)
            ->orderBy('t.creationDateTime', 'DESC')
            // Zwei Uploads im selben Test fallen in dieselbe Sekunde, der
            // Zeitstempel allein entscheidet dann nichts. Ohne einen zweiten,
            // eindeutigen Schluessel liefert die Datenbank irgendeine der
            // gleichrangigen Zeilen — MySQL zufaellig die erwartete,
            // PostgreSQL die andere.
            ->addOrderBy('t.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function testTrackExistsInDatabaseAfterUpload(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('berlin');
        $this->assertNotNull($ride, 'Past Berlin ride fixture should exist');

        $trackCountBefore = $this->countTracksForRide($ride->getId());

        $gpxFile = $this->generateGpxFile(52.50, 13.42, '2024-06-01T19:00:00Z');

        try {
            $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');

            $form = $crawler->selectButton('Track hochladen')->form();
            $this->uploadFileToForm($form, $gpxFile);

            $client->submit($form);

            $trackCountAfter = $this->countTracksForRide($ride->getId());
            $this->assertEquals($trackCountBefore + 1, $trackCountAfter, 'One new track should exist after upload');

            $uploadedTrack = $this->getNewestTrackForRide($ride->getId());

            $this->assertNotNull($uploadedTrack, 'Uploaded track should exist in database');
            $this->assertGreaterThan(0, $uploadedTrack->getDistance(), 'Track should have a distance');
            $this->assertGreaterThan(0, $uploadedTrack->getPoints(), 'Track should have points');
            $this->assertEquals(60, $uploadedTrack->getPoints(), 'Track should have 60 points');
            $this->assertNotNull($uploadedTrack->getStartDateTime(), 'Track should have a start time');
            $this->assertNotNull($uploadedTrack->getEndDateTime(), 'Track should have an end time');
        } finally {
            @unlink($gpxFile);
        }
    }

    public function testFitFileUploadCreatesTrackWithFitSource(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $trackCountBefore = $this->countTracksForRide($ride->getId());

        $fitFile = __DIR__ . '/../Criticalmass/Geo/FitService/fixtures/road-cycling.fit';
        $this->assertFileExists($fitFile, 'FIT fixture should exist');

        $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');

        $form = $crawler->selectButton('Track hochladen')->form();
        $this->uploadFileToForm($form, $fitFile);

        $client->submit($form);

        $this->assertEquals(302, $client->getResponse()->getStatusCode(), 'A FIT upload should redirect just like a GPX upload');

        $this->assertEquals($trackCountBefore + 1, $this->countTracksForRide($ride->getId()), 'One new track should exist after the FIT upload');

        $uploadedTrack = $this->getNewestTrackForRide($ride->getId());

        $this->assertNotNull($uploadedTrack, 'Uploaded FIT track should exist in database');
        $this->assertEquals(Track::TRACK_SOURCE_FIT, $uploadedTrack->getSource(), 'A track imported from a FIT file should carry the FIT source');
        $this->assertGreaterThan(0, $uploadedTrack->getDistance(), 'FIT track should have a calculated distance');
        $this->assertGreaterThan(50, $uploadedTrack->getPoints(), 'FIT track should have its GPS points');
        $this->assertNotNull($uploadedTrack->getStartDateTime(), 'FIT track should have a start time');
        $this->assertNotNull($uploadedTrack->getEndDateTime(), 'FIT track should have an end time');
    }

    public function testTrackDurationIsCalculated(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $gpxFile = $this->generateGpxFile(53.55, 9.99, '2024-07-15T18:00:00Z', 60);

        try {
            $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');

            $form = $crawler->selectButton('Track hochladen')->form();
            $this->uploadFileToForm($form, $gpxFile);

            $client->submit($form);

            $uploadedTrack = $this->getNewestTrackForRide($ride->getId());

            $this->assertNotNull($uploadedTrack, 'Uploaded track should exist');

            $durationSeconds = $uploadedTrack->getDurationInSeconds();
            // 60 points, 2 minutes apart = 118 minutes = 7080 seconds
            $this->assertGreaterThan(6000, $durationSeconds, 'Duration should be roughly 2 hours');
            $this->assertLessThan(8000, $durationSeconds, 'Duration should be roughly 2 hours');
        } finally {
            @unlink($gpxFile);
        }
    }

    public function testTrackDistanceAndDurationShownOnRidePage(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('berlin');
        $this->assertNotNull($ride, 'Past Berlin ride fixture should exist');

        $gpxFile = $this->generateGpxFile(52.50, 13.42, '2024-08-01T18:00:00Z', 65);

        try {
            $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');
            $form = $crawler->selectButton('Track hochladen')->form();
            $this->uploadFileToForm($form, $gpxFile);
            $client->submit($form);

            $crawler = $client->request('GET', $this->buildRideUrl($ride));
            $this->assertEquals(200, $client->getResponse()->getStatusCode());

            $tracksTabContent = $crawler->filter('#tracks')->text();

            $this->assertStringContainsString('km', $tracksTabContent, 'Track distance should be shown');
            $this->assertStringContainsString('km/h', $tracksTabContent, 'Track average speed should be shown');
            $this->assertStringContainsString('testuser', $tracksTabContent, 'Track uploader username should be shown');
        } finally {
            @unlink($gpxFile);
        }
    }

    public function testMultipleTracksOnRidePage(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride, 'Past Hamburg ride fixture should exist');

        $gpxFile1 = $this->generateGpxFile(53.55, 9.99, '2024-09-01T19:00:00Z', 60, 0.01);
        $gpxFile2 = $this->generateGpxFile(53.56, 9.98, '2024-09-01T19:05:00Z', 70, 0.008);

        try {
            // Upload first track
            $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');
            $form = $crawler->selectButton('Track hochladen')->form();
            $this->uploadFileToForm($form, $gpxFile1);
            $client->submit($form);
            $this->assertEquals(302, $client->getResponse()->getStatusCode());

            // Upload second track
            $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');
            $form = $crawler->selectButton('Track hochladen')->form();
            $this->uploadFileToForm($form, $gpxFile2);
            $client->submit($form);
            $this->assertEquals(302, $client->getResponse()->getStatusCode());

            // Check ride page shows tracks
            $crawler = $client->request('GET', $this->buildRideUrl($ride));
            $this->assertEquals(200, $client->getResponse()->getStatusCode());

            // Count track rows in the tracks table (excluding header)
            $trackDataRows = $crawler->filter('#tracks table tr')->reduce(function ($node) {
                return $node->filter('td')->count() > 0;
            });

            // Fixture tracks + our 2 uploaded tracks
            $this->assertGreaterThanOrEqual(2, $trackDataRows->count(), 'At least 2 track rows should be shown');

            // Verify distance values are shown
            $kmCount = 0;
            $crawler->filter('#tracks table td')->each(function ($node) use (&$kmCount) {
                if (str_contains($node->text(), 'km')) {
                    $kmCount++;
                }
            });
            $this->assertGreaterThanOrEqual(2, $kmCount, 'At least 2 tracks should show distance in km');
        } finally {
            @unlink($gpxFile1);
            @unlink($gpxFile2);
        }
    }

    public function testStatisticsAveragedForMultipleTracks(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('berlin');
        $this->assertNotNull($ride, 'Past Berlin ride fixture should exist');
        $rideId = $ride->getId();

        // Track 1: small radius (0.005), 55 points → short distance, ~108 min
        $gpxFile1 = $this->generateGpxFile(52.50, 13.42, '2024-10-15T18:00:00Z', 55, 0.005);
        // Track 2: large radius (0.02), 120 points → long distance, ~238 min
        $gpxFile2 = $this->generateGpxFile(52.50, 13.42, '2024-10-15T18:00:00Z', 120, 0.02);

        try {
            // Upload first track
            $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');
            $form = $crawler->selectButton('Track hochladen')->form();
            $this->uploadFileToForm($form, $gpxFile1);
            $client->submit($form);
            $this->assertEquals(302, $client->getResponse()->getStatusCode());

            $track1 = $this->getNewestTrackForRide($rideId);
            $this->assertNotNull($track1, 'First track should exist after upload');
            $track1Distance = $track1->getDistance();
            $track1Id = $track1->getId();
            $this->assertEquals(55, $track1->getPoints(), 'Track 1 should have 55 points');

            // Upload second track
            $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');
            $form = $crawler->selectButton('Track hochladen')->form();
            $this->uploadFileToForm($form, $gpxFile2);
            $client->submit($form);
            $this->assertEquals(302, $client->getResponse()->getStatusCode());

            $track2 = $this->getNewestTrackForRide($rideId);
            $this->assertNotNull($track2, 'Second track should exist after upload');
            $track2Distance = $track2->getDistance();
            $this->assertNotEquals($track1Id, $track2->getId(), 'Second track should be different from first');
            $this->assertEquals(120, $track2->getPoints(), 'Track 2 should have 120 points');

            // Tracks must have clearly different distances
            $this->assertGreaterThan($track1Distance, $track2Distance, 'Track with larger radius should have greater distance');

            // Load all estimates for this ride
            $em = static::getContainer()->get('doctrine')->getManager();
            $estimates = $em->getRepository(RideEstimate::class)
                ->createQueryBuilder('re')
                ->where('re.ride = :rideId')
                ->setParameter('rideId', $rideId)
                ->orderBy('re.id', 'ASC')
                ->getQuery()
                ->getResult();

            $this->assertGreaterThanOrEqual(2, count($estimates), 'At least 2 ride estimates should exist');

            // Je Konto zaehlt nur die juengste Schaetzung (wie in RideEstimateCalculator)
            $newest = [];

            foreach ($estimates as $estimate) {
                $newest[$estimate->getUser()?->getId() ?? 'guest-' . $estimate->getId()] = $estimate;
            }

            $totalDistance = 0.0;
            $distanceCount = 0;
            $totalDuration = 0.0;
            $durationCount = 0;

            foreach ($newest as $estimate) {
                if ($estimate->getEstimatedDistance()) {
                    $totalDistance += $estimate->getEstimatedDistance();
                    $distanceCount++;
                }
                if ($estimate->getEstimatedDuration()) {
                    $totalDuration += $estimate->getEstimatedDuration();
                    $durationCount++;
                }
            }

            $expectedAvgDistance = $distanceCount > 0 ? $totalDistance / $distanceCount : 0;
            $expectedAvgDuration = $durationCount > 0 ? $totalDuration / $durationCount : 0;

            // Verify ride statistics match the calculated averages
            $updatedRide = $em->getRepository(Ride::class)->find($rideId);
            $this->assertNotNull($updatedRide);

            $this->assertEqualsWithDelta($expectedAvgDistance, $updatedRide->getEstimatedDistance(), 0.01,
                'Ride estimated distance should be the average of one estimate per account');
            $this->assertEqualsWithDelta($expectedAvgDuration, $updatedRide->getEstimatedDuration(), 0.01,
                'Ride estimated duration should be the average of one estimate per account');

            $this->assertGreaterThan(0, $updatedRide->getEstimatedDistance(), 'Estimated distance should be positive');
            $this->assertGreaterThan(0, $updatedRide->getEstimatedDuration(), 'Estimated duration should be positive');

            // Verify estimates have different distances (proving averaging is meaningful)
            $distances = array_filter(array_map(fn($e) => $e->getEstimatedDistance(), $estimates));
            $uniqueDistances = array_unique($distances);
            $this->assertGreaterThanOrEqual(2, count($uniqueDistances),
                'There should be estimates with different distances, proving averaging is meaningful');
        } finally {
            @unlink($gpxFile1);
            @unlink($gpxFile2);
        }
    }

    /**
     * Legt eine Datei mit genau diesem Namen an — das Upload-Formular erkennt das
     * Format am ursprünglichen Dateinamen.
     */
    private function writeNamedFile(string $content, string $name): string
    {
        $directory = sys_get_temp_dir() . '/track_upload_test_' . bin2hex(random_bytes(6));
        mkdir($directory);

        $path = $directory . '/' . $name;
        file_put_contents($path, $content);

        return $path;
    }

    private function removeNamedFile(string $path): void
    {
        @unlink($path);
        @rmdir(dirname($path));
    }

    private function generateTcx(float $startLat, float $startLon, string $startTime, int $pointCount = 60): string
    {
        $dateTime = new \DateTime($startTime);
        $trackpoints = '';

        for ($i = 0; $i < $pointCount; $i++) {
            $angle = 2 * M_PI * $i / $pointCount;

            $trackpoints .= sprintf(
                '<Trackpoint><Time>%s</Time><Position><LatitudeDegrees>%.6f</LatitudeDegrees><LongitudeDegrees>%.6f</LongitudeDegrees></Position></Trackpoint>',
                $dateTime->format('Y-m-d\TH:i:s\Z'),
                $startLat + sin($angle) * 0.01,
                $startLon + cos($angle) * 0.01
            );

            $dateTime->modify('+2 minutes');
        }

        return '<?xml version="1.0" encoding="UTF-8"?><TrainingCenterDatabase xmlns="http://www.garmin.com/xmlschemas/TrainingCenterDatabase/v2"><Activities><Activity Sport="Biking"><Id>' . $startTime . '</Id><Lap StartTime="' . $startTime . '"><Track>'
            . $trackpoints
            . '</Track></Lap></Activity></Activities></TrainingCenterDatabase>';
    }

    /**
     * @return array{\Symfony\Bundle\FrameworkBundle\KernelBrowser, Ride, int}
     */
    private function submitNamedFile(string $content, string $name, string $citySlug = 'hamburg'): array
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity($citySlug);
        $this->assertNotNull($ride, 'Past ride fixture should exist');

        $trackCountBefore = $this->countTracksForRide($ride->getId());
        $path = $this->writeNamedFile($content, $name);

        try {
            $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');

            $form = $crawler->selectButton('Track hochladen')->form();
            $this->uploadFileToForm($form, $path);

            $client->submit($form);
        } finally {
            $this->removeNamedFile($path);
        }

        return [$client, $ride, $trackCountBefore];
    }

    public function testTcxFileUploadCreatesTrack(): void
    {
        [$client, $ride, $trackCountBefore] = $this->submitNamedFile($this->generateTcx(53.55, 9.99, '2024-06-01T19:00:00Z'), 'ride.tcx');

        $this->assertEquals(302, $client->getResponse()->getStatusCode(), 'A TCX upload should redirect just like a GPX upload');
        $this->assertEquals($trackCountBefore + 1, $this->countTracksForRide($ride->getId()));

        $uploadedTrack = $this->getNewestTrackForRide($ride->getId());

        $this->assertEquals(Track::TRACK_SOURCE_GPX, $uploadedTrack->getSource());
        $this->assertEquals(60, $uploadedTrack->getPoints());
    }

    public function testGzippedFitFileUploadCreatesTrackWithFitSource(): void
    {
        $fitContent = (string) file_get_contents(__DIR__ . '/../Criticalmass/Geo/FitService/fixtures/road-cycling.fit');

        [$client, $ride, $trackCountBefore] = $this->submitNamedFile((string) gzencode($fitContent), '12345.fit.gz');

        $this->assertEquals(302, $client->getResponse()->getStatusCode(), 'A gzipped FIT upload should redirect');
        $this->assertEquals($trackCountBefore + 1, $this->countTracksForRide($ride->getId()));
        $this->assertEquals(Track::TRACK_SOURCE_FIT, $this->getNewestTrackForRide($ride->getId())->getSource());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidFiles(): iterable
    {
        yield 'GPX ohne XML' => ['this is not a gpx file', 'ride.gpx', 'ungültige Datei'];
        yield 'GPX mit zu wenigen Punkten' => ['<?xml version="1.0"?><gpx version="1.1"><trk><trkseg><trkpt lat="53.5" lon="10.0"><time>2024-06-01T19:00:00Z</time></trkpt></trkseg></trk></gpx>', 'ride.gpx', 'zu wenige Koordinaten'];
        yield 'FIT kaputt' => ['this is clearly not a FIT file', 'ride.fit', 'FIT-Datei konnte nicht gelesen werden'];
        yield 'TCX kaputt' => ['this is not xml', 'ride.tcx', 'TCX-Datei konnte nicht gelesen werden'];
        yield 'GZ mit kaputtem FIT' => [(string) gzencode('not a fit file'), 'ride.fit.gz', 'FIT-Datei konnte nicht gelesen werden'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidFiles')]
    public function testInvalidFileIsRejectedWithMessage(string $content, string $name, string $expectedMessage): void
    {
        [$client, $ride, $trackCountBefore] = $this->submitNamedFile($content, $name);

        $this->assertNotEquals(302, $client->getResponse()->getStatusCode(), 'An invalid file must not be accepted');
        $this->assertEquals($trackCountBefore, $this->countTracksForRide($ride->getId()), 'No track should be stored for an invalid file');
        $this->assertStringContainsString($expectedMessage, (string) $client->getResponse()->getContent());
    }

    public function testTcxWithTooFewPointsIsRejected(): void
    {
        [$client, $ride, $trackCountBefore] = $this->submitNamedFile($this->generateTcx(53.55, 9.99, '2024-06-01T19:00:00Z', 10), 'ride.tcx');

        $this->assertNotEquals(302, $client->getResponse()->getStatusCode());
        $this->assertEquals($trackCountBefore, $this->countTracksForRide($ride->getId()));
        $this->assertStringContainsString('zu wenige Koordinaten', (string) $client->getResponse()->getContent());
    }

    /**
     * Fund G1: Eine .fit.gz von wenigen hundert Byte hielt einen Worker über eine Minute
     * fest, und /addtrack parste sie zweimal (Validator und Controller).
     */
    public function testCraftedFitGzIsRejectedQuickly(): void
    {
        $start = microtime(true);

        [$client, $ride, $trackCountBefore] = $this->submitNamedFile((string) gzencode(FitFileBuilder::tinyRecords(TrackFileLimits::MAX_POINTS + 1), 9), 'evil.fit.gz');

        // Ganze Anfrage auf geteilten CI-Rechnern; der Fehlerfall dauerte ueber eine Minute.
        $this->assertLessThan(10.0, microtime(true) - $start);
        $this->assertNotEquals(302, $client->getResponse()->getStatusCode());
        $this->assertEquals($trackCountBefore, $this->countTracksForRide($ride->getId()));
        $this->assertStringContainsString('zu viele Punkte', (string) $client->getResponse()->getContent());
    }

    /**
     * Fund F35: /addtrack lief am Upload-Begrenzer vorbei. Er teilt sich jetzt den Eimer
     * mit /upload/file.
     */
    public function testTrackUploadIsRateLimited(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride);

        $limiter = static::getContainer()->get('limiter.upload')->create('user-' . $this->getUser('testuser@criticalmass.in')->getId());
        $gpxFile = $this->generateGpxFile(53.55, 9.99, '2024-06-01T19:00:00Z');

        try {
            $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');
            $this->assertResponseIsSuccessful('Viewing the form does not count.');

            $form = $crawler->selectButton('Track hochladen')->form();
            $this->uploadFileToForm($form, $gpxFile);

            // Den Eimer leeren, als hätte der Nutzer gerade sehr viele Dateien hochgeladen.
            while ($limiter->consume()->isAccepted()) {
            }

            $trackCountBefore = $this->countTracksForRide($ride->getId());
            $client->submit($form);

            $this->assertEquals(429, $client->getResponse()->getStatusCode());
            $this->assertStringContainsString('Zu viele Uploads', (string) $client->getResponse()->getContent());
            $this->assertEquals($trackCountBefore, $this->countTracksForRide($ride->getId()));
        } finally {
            $limiter->reset();
            @unlink($gpxFile);
        }
    }

    /**
     * Review zu G1: Scheiterte die Auswertung nach dem Speichern, blieb ein halber Track
     * ohne Strecke und Polylinien stehen. Jetzt wird alles zurückgerollt, auch die Datei.
     */
    public function testFailedProcessingLeavesNoHalfTrack(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getPastRideForCity('hamburg');
        $this->assertNotNull($ride);

        $trackDirectory = (string) static::getContainer()->getParameter('upload_destination.track');
        $filesBefore = glob($trackDirectory . '/*') ?: [];
        $trackCountBefore = $this->countTracksForRide($ride->getId());
        $gpxFile = $this->generateGpxFile(53.55, 9.99, '2024-06-01T19:00:00Z');

        // Nach dem TrackEventSubscriber, also wenn der Track schon gespeichert ist.
        static::getContainer()->get('event_dispatcher')->addListener(TrackUploadedEvent::NAME, static function (): void {
            throw new \RuntimeException('Auswertung gescheitert');
        }, -100);

        try {
            $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/addtrack');
            $form = $crawler->selectButton('Track hochladen')->form();
            $this->uploadFileToForm($form, $gpxFile);

            $client->submit($form);
        } finally {
            @unlink($gpxFile);
        }

        $this->assertEquals(500, $client->getResponse()->getStatusCode());

        static::getContainer()->get('doctrine')->resetManager();
        $this->assertEquals($trackCountBefore, $this->countTracksForRide($ride->getId()));
        $this->assertEquals($filesBefore, glob($trackDirectory . '/*') ?: [], 'The stored file is removed again.');
    }

    /**
     * #1395: Der MIME-Typ sagt bei Track-Dateien nichts — dieses GPX hält finfo für HTML.
     * Gespeichert wird immer unter .gpx, nie unter einer aus dem Inhalt geratenen Endung.
     */
    public function testGpxThatLooksLikeHtmlIsAcceptedAndStoredAsGpx(): void
    {
        $path = $this->generateGpxFile(53.55, 9.99, '2024-06-01T19:00:00Z');
        $gpx = (string) preg_replace(['/^<\?xml[^>]*\?>\s*/', '/(<gpx[^>]*>)/'], ['', '$1<!-- <html><body> -->'], (string) file_get_contents($path));
        @unlink($path);

        self::assertSame('text/html', (new \finfo(\FILEINFO_MIME_TYPE))->buffer($gpx));

        [$client, $ride, $trackCountBefore] = $this->submitNamedFile($gpx, 'ride.gpx');

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
        $this->assertEquals($trackCountBefore + 1, $this->countTracksForRide($ride->getId()));
        $this->assertMatchesRegularExpression('/^[a-f0-9]+\.gpx$/', (string) $this->getNewestTrackForRide($ride->getId())->getTrackFilename());
    }

    public function testFitFileNamedGpxIsReadAsFit(): void
    {
        $fitContent = (string) file_get_contents(__DIR__ . '/../Criticalmass/Geo/FitService/fixtures/road-cycling.fit');

        [$client, $ride, $trackCountBefore] = $this->submitNamedFile($fitContent, 'ride.gpx');

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
        $this->assertEquals($trackCountBefore + 1, $this->countTracksForRide($ride->getId()));
        $this->assertEquals(Track::TRACK_SOURCE_FIT, $this->getNewestTrackForRide($ride->getId())->getSource());
    }

    public function testBinaryFileIsRejected(): void
    {
        [$client, $ride, $trackCountBefore] = $this->submitNamedFile("\x7FELF" . random_bytes(500), 'ride.gpx');

        $this->assertNotEquals(302, $client->getResponse()->getStatusCode());
        $this->assertEquals($trackCountBefore, $this->countTracksForRide($ride->getId()));
    }

    /**
     * #1395: Der Speicherort lässt sich aus public/ heraus verlegen; Upload, Auswertung und
     * Download benutzen dann alle das eingestellte Verzeichnis.
     */
    public function testTracksCanBeStoredOutsideTheWebRoot(): void
    {
        $directory = sys_get_temp_dir() . '/tracks-' . bin2hex(random_bytes(6));
        $_ENV['UPLOAD_DIR_TRACKS'] = $_SERVER['UPLOAD_DIR_TRACKS'] = $directory;

        try {
            $path = $this->generateGpxFile(53.55, 9.99, '2024-06-01T19:00:00Z');
            $gpx = (string) file_get_contents($path);
            @unlink($path);

            [$client, $ride] = $this->submitNamedFile($gpx, 'ride.gpx');
            $this->assertEquals(302, $client->getResponse()->getStatusCode());

            $track = $this->getNewestTrackForRide($ride->getId());
            $this->assertFileExists($directory . '/' . $track->getTrackFilename());
            $this->assertGreaterThan(0, $track->getPoints());

            $client->request('GET', sprintf('/track/download/%d', $track->getId()));
            $this->assertEquals(200, $client->getResponse()->getStatusCode());
            $this->assertSame($gpx, $client->getInternalResponse()->getContent());

            unlink($directory . '/' . $track->getTrackFilename());
            $client->request('GET', sprintf('/track/download/%d', $track->getId()));
            $this->assertEquals(404, $client->getResponse()->getStatusCode(), 'A track without a file is not found.');
        } finally {
            unset($_ENV['UPLOAD_DIR_TRACKS'], $_SERVER['UPLOAD_DIR_TRACKS']);
            (new \Symfony\Component\Filesystem\Filesystem())->remove($directory);
        }
    }
}
