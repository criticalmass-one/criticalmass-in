<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Geo\TrackFile\TrackFileLimits;
use App\Entity\PhotoImportCandidate;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Tests\Criticalmass\Geo\FitService\FitFileBuilder;

class UnifiedUploadControllerTest extends AbstractControllerTestCase
{
    private const PAGE_URL = '/upload';
    private const UPLOAD_URL = '/upload/file';

    // A valid 1x1 JPEG; a unique marker is appended per upload so the file hash differs.
    private const MINIMAL_JPEG_BASE64 = '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AfwD/2Q==';

    public function testUnifiedUploadPageAccessibleWhenLoggedIn(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $client->request('GET', self::PAGE_URL);

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testUnifiedUploadPageRedirectsAnonymous(): void
    {
        $client = static::createClient();

        $client->request('GET', self::PAGE_URL);

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testFileUploadRejectsInvalidCsrfToken(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $gpxFile = $this->generateGpxFile();

        try {
            $client->request('POST', self::UPLOAD_URL, ['_token' => 'invalid'], ['file' => $this->uploadedFile($gpxFile, 'application/gpx+xml')]);

            $this->assertEquals(403, $client->getResponse()->getStatusCode());
        } finally {
            @unlink($gpxFile);
        }
    }

    public function testOversizedUploadIsRejectedWithMessage(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);

        // PHP legt bei UPLOAD_ERR_INI_SIZE keine temporäre Datei an; der Pfad ist leer.
        $tooLarge = new UploadedFile('', 'ride.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);

        $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $tooLarge]);

        $this->assertEquals(422, $client->getResponse()->getStatusCode());

        $payload = json_decode((string) $client->getResponse()->getContent(), true);
        $this->assertEquals('error', $payload['status']);
        $this->assertStringContainsString('upload_max_filesize', $payload['message']);
    }

    /**
     * Fund G1: /upload/file prüfte die Größe einer Track-Datei nicht.
     */
    public function testTrackAboveTheUploadLimitIsRejectedBeforeParsing(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);
        $path = tempnam(sys_get_temp_dir(), 'big_gpx_');
        file_put_contents($path, str_repeat(' ', TrackFileLimits::MAX_UPLOAD_BYTES + 1));

        // Am BrowserKit-Client vorbei: Der wiese die Datei sonst schon an der
        // upload_max_filesize der CLI ab (2 MB), in Produktion liegt sie bei 64 MB.
        $cookies = [];

        foreach ($client->getCookieJar()->all() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        try {
            $request = Request::create(self::UPLOAD_URL, 'POST', ['_token' => $token], $cookies, ['file' => new UploadedFile($path, 'ride.gpx', 'application/gpx+xml', null, true)]);
            $response = $client->getKernel()->handle($request);
        } finally {
            @unlink($path);
        }

        $this->assertEquals(413, $response->getStatusCode(), (string) $response->getContent());
        $payload = json_decode((string) $response->getContent(), true);
        $this->assertEquals('error', $payload['status']);
        $this->assertStringContainsString('zu groß', $payload['message']);
    }

    public function testCraftedFitGzIsRejectedQuickly(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);
        $path = tempnam(sys_get_temp_dir(), 'evil_fit_');
        file_put_contents($path, (string) gzencode(FitFileBuilder::tinyRecords(TrackFileLimits::MAX_POINTS + 1), 9));
        $start = microtime(true);

        try {
            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => new UploadedFile($path, 'evil.fit.gz', 'application/gzip', null, true)]);
        } finally {
            @unlink($path);
        }

        // Ganze Anfrage auf geteilten CI-Rechnern; der Fehlerfall dauerte ueber eine Minute.
        $this->assertLessThan(10.0, microtime(true) - $start);
        $this->assertEquals(422, $client->getResponse()->getStatusCode());
        $this->assertStringContainsString('zu viele Punkte', json_decode((string) $client->getResponse()->getContent(), true)['message']);
    }

    public function testGpxFarFromAnyRideIsSkipped(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);
        $before = $this->countTrackCandidates('testuser@criticalmass.in');
        $gpxFile = $this->generateGpxFile();

        try {
            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $this->uploadedFile($gpxFile, 'application/gpx+xml')]);

            $this->assertEquals(200, $client->getResponse()->getStatusCode());

            $payload = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertEquals('skipped', $payload['status']);
            $this->assertEquals('track', $payload['kind']);
            $this->assertSame($before, $this->countTrackCandidates('testuser@criticalmass.in'));
        } finally {
            @unlink($gpxFile);
        }
    }

    public function testGpxThroughTheMeetingPointAtStartTimeIsMatched(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);
        $ride = $this->rideWithMeetingPoint();
        $gpxFile = $this->generateRideGpxFile($ride);

        try {
            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $this->uploadedFile($gpxFile, 'application/gpx+xml')]);

            $payload = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertEquals('matched', $payload['status'], $payload['message'] ?? '');

            $candidate = $this->findTrackCandidate('testuser@criticalmass.in');
            $this->assertNotNull($candidate);
            $this->assertSame($ride->getId(), $candidate->getRide()?->getId());
        } finally {
            @unlink($gpxFile);
        }
    }

    public function testATrackForARideWithOwnTrackIsADuplicate(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);
        $ride = $this->rideWithMeetingPoint();

        $em = static::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['email' => 'testuser@criticalmass.in']);
        $existing = (new Track())->setUser($user)->setRide($ride)->setSource(Track::TRACK_SOURCE_GPX);
        $em->persist($existing);
        $em->flush();

        $before = $this->countTrackCandidates('testuser@criticalmass.in');
        $gpxFile = $this->generateRideGpxFile($ride);

        try {
            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $this->uploadedFile($gpxFile, 'application/gpx+xml')]);

            $payload = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertEquals('duplicate', $payload['status'], $payload['message'] ?? '');
            $this->assertSame($before, $this->countTrackCandidates('testuser@criticalmass.in'));
        } finally {
            @unlink($gpxFile);
            $existing = $em->find(Track::class, $existing->getId());
            $existing?->setEnabled(false);
            $em->flush();
        }
    }

    public function testDuplicateTrackIsDetected(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);
        $gpxFile = $this->generateRideGpxFile($this->rideWithMeetingPoint());

        try {
            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $this->uploadedFile($gpxFile, 'application/gpx+xml')]);
            $this->assertEquals(200, $client->getResponse()->getStatusCode());

            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $this->uploadedFile($gpxFile, 'application/gpx+xml')]);
            $payload = json_decode((string) $client->getResponse()->getContent(), true);

            $this->assertEquals('duplicate', $payload['status']);
        } finally {
            @unlink($gpxFile);
        }
    }

    public function testUnsupportedFileTypeReturnsError(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);

        $pdf = tempnam(sys_get_temp_dir(), 'doc') . '.pdf';
        file_put_contents($pdf, '%PDF-1.4 not really');

        try {
            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $this->uploadedFile($pdf, 'application/pdf')]);

            $this->assertEquals(422, $client->getResponse()->getStatusCode());
            $payload = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertEquals('error', $payload['status']);
        } finally {
            @unlink($pdf);
        }
    }

    public function testImageGetsStaged(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);
        $jpeg = $this->generateJpegFile();

        try {
            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $this->uploadedFile($jpeg, 'image/jpeg')]);

            $this->assertEquals(200, $client->getResponse()->getStatusCode());

            $payload = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertEquals('staged', $payload['status']);
            $this->assertEquals('photo', $payload['kind']);

            $candidate = $this->findPhotoCandidate('testuser@criticalmass.in');
            $this->assertNotNull($candidate, 'A staged photo candidate should have been persisted');
            $this->assertNull($candidate->getRide(), 'A freshly staged photo has no ride yet');
        } finally {
            @unlink($jpeg);
        }
    }

    public function testInvalidImageReturnsError(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);

        $fake = tempnam(sys_get_temp_dir(), 'fakeimg') . '.jpg';
        file_put_contents($fake, 'this is definitely not an image');

        try {
            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $this->uploadedFile($fake, 'image/jpeg')]);

            $this->assertEquals(422, $client->getResponse()->getStatusCode());
            $payload = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertEquals('error', $payload['status']);
        } finally {
            @unlink($fake);
        }
    }

    private function uploadToken(\Symfony\Bundle\FrameworkBundle\KernelBrowser $client): string
    {
        $crawler = $client->request('GET', self::PAGE_URL);
        $html = $crawler->html();

        $this->assertMatchesRegularExpression('/data-unified-upload-csrf-token-value="([^"]+)"/', $html);
        preg_match('/data-unified-upload-csrf-token-value="([^"]+)"/', $html, $matches);

        return $matches[1];
    }

    /**
     * Small circular GPX track at a date without a ride fixture (so it gets skipped).
     * A unique marker keeps the file hash distinct per run for the dedup check.
     */
    private function generateGpxFile(string $startTime = '2001-01-01T19:00:00Z', float $lat = 41.40, float $lon = 2.17): string
    {
        $marker = uniqid('run', true);

        $gpx = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $gpx .= sprintf('<gpx version="1.1" creator="test-%s"><trk><name>Unified Test</name><trkseg>' . "\n", $marker);

        $dateTime = new \DateTime($startTime);

        for ($i = 0; $i < 30; $i++) {
            $angle = 2 * M_PI * $i / 30;
            $gpx .= sprintf(
                '<trkpt lat="%.6f" lon="%.6f"><time>%s</time></trkpt>' . "\n",
                $lat + sin($angle) * 0.01,
                $lon + cos($angle) * 0.01,
                $dateTime->format('Y-m-d\TH:i:s\Z'),
            );
            $dateTime->modify('+2 minutes');
        }

        $gpx .= '</trkseg></trk></gpx>';

        $tmpFile = tempnam(sys_get_temp_dir(), 'unified_gpx_') . '.gpx';
        file_put_contents($tmpFile, $gpx);

        return $tmpFile;
    }

    /**
     * Die jüngste vergangene Tour mit Treffpunkt, zu der testuser noch keinen sichtbaren Track hat.
     */
    private function rideWithMeetingPoint(): Ride
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        $ride = $em->createQueryBuilder()
            ->select('r')
            ->from(Ride::class, 'r')
            ->where('r.latitude IS NOT NULL')
            ->andWhere('NOT EXISTS (SELECT t.id FROM ' . Track::class . ' t JOIN t.user u WHERE t.ride = r AND u.email = :email AND t.enabled = true AND t.deleted = false)')
            ->setParameter('email', 'testuser@criticalmass.in')
            ->andWhere('r.longitude IS NOT NULL')
            ->andWhere('r.enabled = true')
            ->andWhere('r.dateTime < :now')
            ->setParameter('now', new \DateTime())
            ->orderBy('r.dateTime', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        $this->assertInstanceOf(Ride::class, $ride);

        return $ride;
    }

    /**
     * Anfahrt aus 2 km, ab zehn Minuten vor der Abfahrt am Treffpunkt, dann 30 Minuten mitfahren.
     * Ein Punkt pro Minute; ein Marker im creator-Attribut macht den Hash je Lauf eindeutig.
     */
    private function generateRideGpxFile(Ride $ride): string
    {
        $latitude = (float) $ride->getLatitude();
        $longitude = (float) $ride->getLongitude();
        $start = $ride->getDateTime()->getTimestamp();

        $points = [];

        for ($minute = -20; $minute <= -10; ++$minute) {
            $fraction = ($minute + 20) / 10;
            $points[] = [$latitude - 0.018 * (1 - $fraction), $longitude, $start + $minute * 60];
        }

        for ($minute = -9; $minute <= 2; ++$minute) {
            $points[] = [$latitude, $longitude, $start + $minute * 60];
        }

        for ($minute = 3; $minute <= 33; ++$minute) {
            $points[] = [$latitude + 0.0018 * ($minute - 2), $longitude + 0.001 * ($minute - 2), $start + $minute * 60];
        }

        $gpx = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $gpx .= sprintf('<gpx version="1.1" creator="test-%s"><trk><name>Abendradfahrt</name><trkseg>' . "\n", uniqid('run', true));

        foreach ($points as [$pointLatitude, $pointLongitude, $timestamp]) {
            $gpx .= sprintf('<trkpt lat="%.6f" lon="%.6f"><time>%s</time></trkpt>' . "\n", $pointLatitude, $pointLongitude, gmdate('Y-m-d\\TH:i:s\\Z', $timestamp));
        }

        $gpx .= '</trkseg></trk></gpx>';

        $tmpFile = tempnam(sys_get_temp_dir(), 'unified_gpx_') . '.gpx';
        file_put_contents($tmpFile, $gpx);

        return $tmpFile;
    }

    private function countTrackCandidates(string $email): int
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);

        return $em->getRepository(TrackImportCandidate::class)->count(['user' => $user]);
    }

    private function generateJpegFile(): string
    {
        // Valid JPEG bytes plus a unique trailing marker → distinct hash per run, header
        // stays intact so the image still decodes.
        $bytes = base64_decode(self::MINIMAL_JPEG_BASE64) . "\n<!--" . uniqid('img', true) . "-->";

        $tmpFile = tempnam(sys_get_temp_dir(), 'unified_jpg_') . '.jpg';
        file_put_contents($tmpFile, $bytes);

        return $tmpFile;
    }

    private function uploadedFile(string $path, string $mimeType): UploadedFile
    {
        return new UploadedFile($path, basename($path), $mimeType, null, true);
    }

    private function findTrackCandidate(string $email): ?TrackImportCandidate
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);

        return $em->getRepository(TrackImportCandidate::class)->findOneBy([
            'user' => $user,
            'source' => TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD,
        ], ['id' => 'DESC']);
    }

    private function findPhotoCandidate(string $email): ?PhotoImportCandidate
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);

        return $em->getRepository(PhotoImportCandidate::class)->findOneBy([
            'user' => $user,
        ], ['id' => 'DESC']);
    }
}
