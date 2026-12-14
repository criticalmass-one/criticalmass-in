<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Participation;
use App\Entity\PhotoImportCandidate;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use Symfony\Component\HttpFoundation\File\UploadedFile;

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
        $before = $this->countTrackCandidates('testuser@criticalmass.in');

        try {
            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $this->uploadedFile($gpxFile, 'application/gpx+xml')]);

            $payload = json_decode((string) $client->getResponse()->getContent(), true);
            $this->assertEquals('published', $payload['status'], $payload['message'] ?? '');
            $this->assertSame($ride->getTitle(), $payload['ride']);
            $this->assertNotEmpty($payload['url']);

            // Eindeutig erkannt heißt: Der Track hängt an der Tour, nichts wartet auf eine Bestätigung.
            $em = static::getContainer()->get('doctrine')->getManager();
            $user = $em->getRepository(User::class)->findOneBy(['email' => 'testuser@criticalmass.in']);
            $this->assertCount(1, $em->getRepository(Track::class)->findVisibleByUserAndRide($user, $ride));
            $this->assertSame($before, $this->countTrackCandidates('testuser@criticalmass.in'));
        } finally {
            @unlink($gpxFile);
            $this->hideTracks($ride);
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
        $existing = (new Track())->setUser($user)->setUsername('testuser')->setRide($ride)->setSource(Track::TRACK_SOURCE_GPX);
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
        $ride = $this->rideWithMeetingPoint();
        $gpxFile = $this->generateRideGpxFile($ride);

        try {
            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $this->uploadedFile($gpxFile, 'application/gpx+xml')]);
            $this->assertEquals(200, $client->getResponse()->getStatusCode());

            $client->request('POST', self::UPLOAD_URL, ['_token' => $token], ['file' => $this->uploadedFile($gpxFile, 'application/gpx+xml')]);
            $payload = json_decode((string) $client->getResponse()->getContent(), true);

            $this->assertEquals('duplicate', $payload['status']);
        } finally {
            @unlink($gpxFile);
            $this->hideTracks($ride);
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

    public function testPhotosOfAnAttendedRideAreAssignedWhenTheBatchEnds(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);

        $em = static::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['email' => 'testuser@criticalmass.in']);
        $ride = $this->rideOnADayWithoutOwnTracksOrParticipations($user);

        $participation = (new Participation())->setUser($user)->setRide($ride)->setGoingYes(true)->setGoingMaybe(false)->setGoingNo(false);
        $em->persist($participation);
        $em->flush();

        $this->stagePhoto($user, $ride->getDateTime());
        $this->stagePhoto($user, $ride->getDateTime());
        $photosBefore = $this->countPhotos($ride);

        try {
            $client->request('POST', '/upload/photos/assign', ['_token' => $token]);

            $this->assertEquals(200, $client->getResponse()->getStatusCode());
            $payload = json_decode((string) $client->getResponse()->getContent(), true);

            // Andere Tests lassen Kandidaten liegen; gezählt wird deshalb nur die Galerie dieser Tour.
            $own = array_values(array_filter($payload['assigned'], static fn (array $gallery): bool => $gallery['ride'] === $ride->getTitle()));

            $this->assertCount(1, $own);
            $this->assertGreaterThanOrEqual(2, $own[0]['count']);
            $this->assertStringEndsWith('/listphotos', $own[0]['url']);
            $this->assertSame($photosBefore + $own[0]['count'], $this->countPhotos($ride));
        } finally {
            $em->remove($em->find(Participation::class, $participation->getId()));
            $em->flush();
        }
    }

    public function testPhotosWithoutAnySignalStayOpen(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $token = $this->uploadToken($client);

        $em = static::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['email' => 'testuser@criticalmass.in']);

        // Ein Tag ohne Tour: nichts, woran die Galerie hängen könnte.
        $candidate = $this->stagePhoto($user, new \DateTime('2003-03-03 12:00:00'));

        try {
            $client->request('POST', '/upload/photos/assign', ['_token' => $token]);

            $payload = json_decode((string) $client->getResponse()->getContent(), true);

            $this->assertSame([], $payload['assigned']);
            $this->assertGreaterThanOrEqual(1, $payload['open']);

            $crawler = $client->request('GET', self::PAGE_URL);
            $this->assertGreaterThan(0, $crawler->filter('#upload-open form')->count(), 'Die offene Galerie steht auf der Upload-Seite.');
        } finally {
            $em->remove($em->find(PhotoImportCandidate::class, $candidate->getId()));
            $em->flush();
        }
    }

    public function testAssignRejectsInvalidCsrfToken(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $client->request('POST', '/upload/photos/assign', ['_token' => 'invalid']);

        $this->assertEquals(403, $client->getResponse()->getStatusCode());
    }

    /**
     * Eine vergangene Tour an einem Tag mit mehreren Touren, an dem der Nutzer weder einen Track
     * noch eine Zusage hat — erst die Zusage des Tests macht die Galerie dann eindeutig.
     */
    private function rideOnADayWithoutOwnTracksOrParticipations(User $user): Ride
    {
        $container = static::getContainer();
        $em = $container->get('doctrine')->getManager();

        $rides = $em->getRepository(Ride::class)->createQueryBuilder('r')
            ->where('r.dateTime < :now')
            ->andWhere('r.enabled = true')
            ->setParameter('now', new \DateTime())
            ->orderBy('r.dateTime', 'DESC')
            ->getQuery()
            ->getResult();

        foreach ($rides as $ride) {
            $sameDay = $em->getRepository(Ride::class)->findByDate($ride->getDateTime());

            if (count($sameDay) > 1
                && [] === $em->getRepository(Track::class)->findRidesWithVisibleTrack($user, $sameDay)
                && [] === $em->getRepository(Participation::class)->findRidesAttendedBy($user, $sameDay)
            ) {
                return $ride;
            }
        }

        $this->fail('Die Fixtures enthalten keinen passenden Tag.');
    }

    private function stagePhoto(User $user, \DateTime $takenAt): PhotoImportCandidate
    {
        $hash = sha1(uniqid('staged', true));
        static::getContainer()->get('oneup_flysystem.flysystem_photo_candidate_filesystem')->write($hash . '.jpg', base64_decode(self::MINIMAL_JPEG_BASE64) . $hash);

        $candidate = (new PhotoImportCandidate())
            ->setUser($user)
            ->setFileHash($hash)
            ->setStagedFilename($hash . '.jpg')
            ->setOriginalName($hash . '.jpg')
            ->setMimeType('image/jpeg')
            ->setExifCreationDate(clone $takenAt);

        $em = static::getContainer()->get('doctrine')->getManager();
        $em->persist($candidate);
        $em->flush();

        return $candidate;
    }

    private function countPhotos(Ride $ride): int
    {
        return (int) static::getContainer()->get('doctrine')->getManager()->createQueryBuilder()
            ->select('COUNT(p.id)')
            ->from(\App\Entity\Photo::class, 'p')
            ->where('p.ride = :ride')
            ->setParameter('ride', $ride->getId())
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function hideTracks(Ride $ride): void
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();
        $user = $em->getRepository(User::class)->findOneBy(['email' => 'testuser@criticalmass.in']);

        foreach ($em->getRepository(Track::class)->findVisibleByUserAndRide($user, $em->find(Ride::class, $ride->getId())) as $track) {
            $track->setEnabled(false);
        }

        $em->flush();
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

    private function findPhotoCandidate(string $email): ?PhotoImportCandidate
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]);

        return $em->getRepository(PhotoImportCandidate::class)->findOneBy([
            'user' => $user,
        ], ['id' => 'DESC']);
    }
}
