<?php declare(strict_types=1);

namespace Tests\Criticalmass\DataExport;

use App\Criticalmass\DataExport\UserDataExporter;
use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Entity\ApiToken;
use App\Entity\ForumSubscription;
use App\Entity\PhotoImportCandidate;
use App\Entity\PlannedRoute;
use App\Entity\Post;
use App\Entity\PostReport;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\RideRoute;
use App\Entity\SocialNetworkProfile;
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
        self::assertCount(2, $gpxFiles);

        foreach ($gpxFiles as $name) {
            self::assertStringContainsString('<trkpt', $entries[$name]);
            self::assertStringContainsString($name, $entries[dirname($name) . '.csv']);
        }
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
