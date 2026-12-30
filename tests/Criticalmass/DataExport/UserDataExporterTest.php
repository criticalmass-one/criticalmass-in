<?php declare(strict_types=1);

namespace Tests\Criticalmass\DataExport;

use App\Criticalmass\DataExport\UserDataExporter;
use App\Criticalmass\Geo\Coord\Coord;
use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Entity\ApiToken;
use App\Entity\ForumSubscription;
use App\Entity\Photo;
use App\Entity\PhotoImportCandidate;
use App\Entity\PlannedRoute;
use App\Entity\Post;
use App\Entity\PostReport;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\RideRoute;
use App\Entity\SocialNetworkProfile;
use App\Entity\TrackImportCandidate;
use App\Entity\User;
use App\Enum\PostReportReasonEnum;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Criticalmass\PlannedRoute\RouteTestFiles;

/**
 * Was außer Profil, Teilnahmen, Tracks und Fotos im Export steht. Zu jeder Zeile
 * des Kontos gibt es dieselbe eines anderen Kontos, die nicht im Export stehen darf.
 *
 * Jeder Test läuft in einer Transaktion, die am Ende zurückgerollt wird.
 */
class UserDataExporterTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Ride $ride;

    /** @var list<string> */
    private array $trackFiles = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConnection()->beginTransaction();

        $ride = $this->entityManager->getRepository(Ride::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(Ride::class, $ride);
        $this->ride = $ride;
    }

    protected function tearDown(): void
    {
        $this->entityManager->getConnection()->rollBack();
        array_map(unlink(...), $this->trackFiles);

        parent::tearDown();
    }

    public function testTheExportHoldsEverythingOfTheAccountAndNothingOfOthers(): void
    {
        $own = $this->createAccount('eigen');
        $this->createAccount('fremd');

        $entries = $this->export($own);

        foreach (['beitraege.csv', 'social-media-profile.csv', 'offene-uploads.csv', 'api-zugriffe.csv', 'app-schreibzugriffe.csv', 'routen.csv', 'meldungen.csv'] as $name) {
            self::assertStringContainsString('eigen', $entries[$name], $name);
        }

        foreach ($entries as $name => $content) {
            self::assertStringNotContainsString('fremd', $content, $name);
        }

        self::assertSame(2, substr_count($entries['beitraege.csv'], 'eigen-beitrag'));
        self::assertStringContainsString('deaktiviert', $entries['beitraege.csv'], 'Ausgeblendete Beiträge gehören dazu.');
        self::assertStringContainsString('53.55;9.99', $entries['beitraege.csv']);
        self::assertStringContainsString(';123;', $entries['schaetzungen.csv']);
        self::assertStringContainsString('Das gesamte Forum', $entries['forum-abos.csv']);

        self::assertStringContainsString('deaktiviert', $entries['tourverlaeufe.csv'], 'Entfernte Verläufe gehören dazu.');
        $gpxFiles = array_filter(array_keys($entries), static fn (string $name): bool => str_ends_with($name, '.gpx'));
        self::assertCount(3, $gpxFiles);

        foreach ($gpxFiles as $name) {
            self::assertStringContainsString('<trkpt', $entries[$name]);
            self::assertStringContainsString($name, $entries[dirname($name) . '.csv']);
        }
    }

    public function testPhotosAreListedWithTheirRecordingData(): void
    {
        $csv = $this->export($this->createAccount('eigen'))['fotos.csv'];

        foreach (['eigen-kamera', 'eigen-ort', '53.56;9.98', '2026-11-27T19:30:00', '2026-11-28T08:00:00'] as $value) {
            self::assertStringContainsString($value, $csv);
        }
    }

    public function testATrackCandidateWithoutAFileKeepsItsCourse(): void
    {
        $user = $this->createAccount('eigen');
        array_map(unlink(...), $this->trackFiles);
        $this->trackFiles = [];

        $entries = $this->export($user);

        self::assertStringContainsString('eigen-verlauf;' . "\n", $entries['offene-uploads.csv']);
        self::assertSame([], array_filter(array_keys($entries), static fn (string $name): bool => str_starts_with($name, 'offene-uploads/')));
    }

    public function testTheExportLeavesOnlyTheArchiveInTheTemporaryDirectory(): void
    {
        $user = $this->createAccount('eigen');
        $pattern = sys_get_temp_dir() . '/cm-export-*';
        $before = glob($pattern) ?: [];

        $path = static::getContainer()->get(UserDataExporter::class)->export($user);
        $created = array_values(array_diff(glob($pattern) ?: [], $before));
        unlink($path);

        self::assertSame([basename($path)], array_map(basename(...), $created));
    }

    public function testTheProfileNamesLoginDataButNoSecrets(): void
    {
        $user = $this->createAccount('eigen')
            ->setFacebookId('fb-4711')
            ->setFacebookAccessToken('geheimer-anbieter-token');
        $this->entityManager->flush();

        $json = $this->export($user)['profil.json'];
        $profile = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame('fb-4711', $profile['facebook_id']);
        self::assertSame('eigen-token', $profile['api_tokens'][0]['name']);
        self::assertSame([], $profile['passkeys']);
        self::assertSame([], $profile['verbundene_apps']);
        self::assertStringNotContainsString('geheimer-anbieter-token', $json);
        self::assertStringNotContainsString($this->entityManager->getConnection()->fetchOne('SELECT token_hash FROM api_token WHERE user_id = ?', [$user->getId()]), $json);
    }

    /** Alte Zeilen haben keinen Zeitpunkt. */
    public function testRowsWithoutATimestampAreExported(): void
    {
        $user = $this->createAccount('eigen');
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('UPDATE post SET datetime = NULL WHERE user_id = ?', [$user->getId()]);
        $connection->executeStatement('UPDATE ride_estimate SET datetime = NULL WHERE user_id = ?', [$user->getId()]);
        $this->entityManager->clear();

        $user = $this->entityManager->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $user);

        $entries = $this->export($user);

        self::assertStringContainsString('eigen-beitrag', $entries['beitraege.csv']);
        self::assertStringContainsString(';123;', $entries['schaetzungen.csv']);
    }

    public function testTextThatLooksLikeAFormulaStaysText(): void
    {
        $user = $this->createAccount('formel');
        $post = $this->entityManager->getRepository(Post::class)->findOneBy(['user' => $user, 'enabled' => true]);
        self::assertInstanceOf(Post::class, $post);
        $post->setText('=1+2')->setLongitude(-9.5);
        $this->entityManager->flush();

        $csv = $this->export($user)['beitraege.csv'];

        self::assertStringContainsString("'=1+2", $csv);
        self::assertStringContainsString(';-9.5', $csv);
    }

    public function testAClearedRideRouteIsListedWithoutAFile(): void
    {
        $user = $this->createAccount('geleert');
        $rideRoute = $this->entityManager->getRepository(RideRoute::class)->findOneBy(['user' => $user]);
        self::assertInstanceOf(RideRoute::class, $rideRoute);
        $rideRoute->clearCourse();
        $this->entityManager->flush();

        $entries = $this->export($user);

        self::assertStringContainsString('deaktiviert', $entries['tourverlaeufe.csv']);
        self::assertStringNotContainsString('.gpx', $entries['tourverlaeufe.csv']);
        self::assertSame([], preg_grep('#^tourverlaeufe/#', array_keys($entries)));
    }

    public function testARouteRemovedByAnotherAccountIsOnlyInTheExportOfItsAuthor(): void
    {
        $author = $this->createAccount('eigen');
        $remover = $this->createAccount('fremd');
        $rideRoute = $this->entityManager->getRepository(RideRoute::class)->findOneBy(['user' => $author]);
        self::assertInstanceOf(RideRoute::class, $rideRoute);
        $rideRoute->disable($remover);
        $this->entityManager->flush();
        $file = sprintf('tourverlaeufe/%d.gpx', $rideRoute->getId());

        self::assertArrayHasKey($file, $this->export($author));

        $entries = $this->export($remover);
        self::assertArrayNotHasKey($file, $entries);
        self::assertStringNotContainsString($file, $entries['tourverlaeufe.csv']);
    }

    private function createAccount(string $marker): User
    {
        $user = (new User())->setUsername($marker . '-konto')->setEmail($marker . '-export@example.org')->setEnabled(true);
        $this->entityManager->persist($user);

        $post = (new Post())->setUser($user)->setRide($this->ride)->setText($marker . '-beitrag')->setLatitude(53.55)->setLongitude(9.99);
        $this->entityManager->persist($post);
        $this->entityManager->persist((new Post())->setUser($user)->setText($marker . '-beitrag, ausgeblendet')->setEnabled(false));

        $this->entityManager->persist((new RideEstimate())->setUser($user)->setRide($this->ride)->setEstimatedParticipants(123));
        $this->entityManager->persist((new ForumSubscription())->setUser($user)->setGlobalScope(true));
        $this->entityManager->persist((new PostReport($post))->setReporter($user)->setReason(PostReportReasonEnum::OTHER)->setExplanation($marker . '-meldung'));
        $this->entityManager->persist((new SocialNetworkProfile())->setCreatedBy($user)->setCity($this->ride->getCity())->setNetwork('homepage')->setIdentifier('https://example.org/' . $marker));
        $this->entityManager->persist((new PhotoImportCandidate())->setUser($user)->setFileHash(sha1($marker))->setStagedFilename($marker)->setOriginalName($marker . '.jpg'));

        $photo = (new Photo())
            ->setLocation($marker . '-ort')
            ->setExifCamera($marker . '-kamera')
            ->setExifCreationDate(new \DateTime('2026-11-27 19:30:00'))
            ->setCreationDateTime(new \DateTime('2026-11-28 08:00:00'));
        $photo->setLatitude(53.56);
        $photo->setLongitude(9.98);
        $photo->setUser($user);
        $photo->setRide($this->ride);
        $photo->setCity($this->ride->getCity());
        $photo->setImageName($marker . '-export.jpg');
        $this->entityManager->persist($photo);
        $this->entityManager->persist($this->trackCandidate($user, $marker));

        $plannedRoute = $this->plannedRoute($user, $marker . '-route');
        $this->entityManager->persist($plannedRoute);
        $this->entityManager->persist((new RideRoute())->setUser($user)->setRide($this->ride)->setPolyline($plannedRoute->getPolyline())->setDistance(1.0)->setEnabled(false));

        $apiToken = (new ApiToken($user))->setName($marker . '-token')->setPurpose('Test');
        $apiToken->generate();
        $this->entityManager->persist($apiToken);
        $this->entityManager->flush();

        $connection = $this->entityManager->getConnection();
        $connection->insert('api_access_log', [
            'api_token_id' => $apiToken->getId(),
            'created_at' => '2026-12-01 12:00:00',
            'method' => 'GET',
            'path' => '/api/' . $marker,
            'status' => 200,
            'duration_ms' => 5,
            'ip' => '192.0.2.1',
        ]);
        $connection->insert('mcp_write_log', [
            'created_at' => '2026-12-01 12:00:00',
            'user_id' => $user->getId(),
            'client_id' => 'app',
            'tool' => 'create_ride',
            'target' => $marker,
            'success' => 'true',
        ]);

        return $user;
    }

    private function trackCandidate(User $user, string $marker): TrackImportCandidate
    {
        $filename = $marker . '-export-test.gpx';
        $directory = (string) static::getContainer()->getParameter('upload_destination.track');

        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        file_put_contents($directory . '/' . $filename, RouteTestFiles::track(61));
        $this->trackFiles[] = $directory . '/' . $filename;

        return (new TrackImportCandidate())
            ->setUser($user)
            ->setSource(TrackImportCandidate::CANDIDATE_SOURCE_UPLOAD)
            ->setType('Ride')
            ->setName($marker . '-track')
            ->setTrackFilename($filename)
            ->setStartDateTime(new \DateTime('2026-11-27 19:00:00'))
            ->setStartCoord(new Coord(53.55, 9.99))
            ->setEndCoord(new Coord(53.56, 9.99))
            ->setElapsedTime(3600)
            ->setDistance(5000.0)
            ->setPolyline($marker . '-verlauf');
    }

    private function plannedRoute(User $user, string $title): PlannedRoute
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'route_');
        file_put_contents($file, RouteTestFiles::track(61));

        try {
            return static::getContainer()->get(PlannedRouteImporter::class)->import($user, $file, 'runde.gpx', $title);
        } finally {
            unlink($file);
        }
    }

    /**
     * @return array<string, string> Dateiname im ZIP → Inhalt
     */
    private function export(User $user): array
    {
        $path = static::getContainer()->get(UserDataExporter::class)->export($user);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));

        $entries = [];

        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }

        $zip->close();
        unlink($path);

        return $entries;
    }
}
