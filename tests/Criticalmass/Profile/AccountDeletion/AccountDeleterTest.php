<?php declare(strict_types=1);

namespace Tests\Criticalmass\Profile\AccountDeletion;

use App\Criticalmass\Profile\AccountDeletion\AccountDeleter;
use App\Entity\Photo;
use App\Entity\User;
use App\OAuth2\TokenSubject;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Laeuft in einer Transaktion, die danach zurueckgenommen wird; die Datenbank bleibt
 * unveraendert.
 */
final class AccountDeleterTest extends KernelTestCase
{
    private const string NOW = '2026-06-01 10:00:00';

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private int $userId;
    private int $rideId;

    /** @var list<string> */
    private array $createdFiles = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get('doctrine')->getManager();
        $this->connection = $this->entityManager->getConnection();
        $this->connection->beginTransaction();

        $user = User::forEmail('konto-loeschen@example.org');
        $user->setUsername('Konto Loeschtest')->setEnabled(true)->setStravaId('987654');
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $this->userId = (int) $user->getId();
        $this->rideId = (int) $this->connection->fetchOne('SELECT MIN(id) FROM ride');
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();

        foreach ($this->createdFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /** Wer eine Tabelle mit Verweis auf das Konto anlegt, muss hier entscheiden. */
    public function testEveryReferenceToAnAccountIsDecided(): void
    {
        $references = $this->connection->fetchFirstColumn(
            "SELECT c.conrelid::regclass::text || '.' || a.attname FROM pg_constraint c
             JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
             WHERE c.contype = 'f' AND c.confrelid = 'app_user'::regclass ORDER BY 1",
        );

        $decided = array_map(static fn (string $table): string => $table . '.user_id', AccountDeleter::DELETED);

        foreach (AccountDeleter::ANONYMIZED as $table => $columns) {
            foreach ($columns as $column) {
                $decided[] = $table . '.' . $column;
            }
        }

        sort($references);
        sort($decided);

        self::assertSame($references, $decided);
    }

    public function testPersonalDataGoesAndPublicContributionsStayWithoutAName(): void
    {
        $user = $this->user();
        $trackId = $this->insert('track', ['user_id' => $this->userId, 'ride_id' => $this->rideId, 'username' => 'Konto Loeschtest', 'stravaactitityid' => 42, 'enabled' => true, 'deleted' => false, 'reviewed' => true, 'trackfilename' => 'konto-test.gpx', 'startpoint' => 5, 'endpoint' => 90, 'points' => 100, 'distance' => 12.5]);
        $this->insert('track_polyline', ['track_id' => $trackId, 'resolution' => 1, 'polyline' => 'abc', 'numpoints' => 2, 'createdat' => self::NOW]);
        $hiddenTrackId = $this->insert('track', ['user_id' => $this->userId, 'ride_id' => $this->rideId, 'enabled' => false, 'deleted' => false, 'reviewed' => true, 'trackfilename' => 'konto-test-hidden.gpx']);
        $this->insert('track_polyline', ['track_id' => $hiddenTrackId, 'resolution' => 1, 'polyline' => 'abc', 'numpoints' => 2, 'createdat' => self::NOW]);
        $photoId = $this->photo('konto-test.jpg', enabled: true);
        $hiddenPhotoId = $this->photo('konto-test-hidden.jpg', enabled: false);
        $postId = $this->insert('post', ['user_id' => $this->userId, 'ride_id' => $this->rideId, 'message' => 'Schoene Tour', 'datetime' => self::NOW, 'enabled' => true, 'latitude' => 53.5, 'longitude' => 9.9]);
        $withdrawnPostId = $this->insert('post', ['user_id' => $this->userId, 'ride_id' => $this->rideId, 'message' => 'Zurueckgezogen', 'datetime' => self::NOW, 'enabled' => false]);
        $reportedPostId = $this->insert('post', ['user_id' => $this->userId, 'ride_id' => $this->rideId, 'message' => 'Gemeldet', 'datetime' => self::NOW, 'enabled' => false]);
        $withdrawnThreadId = $this->insert('thread', ['title' => 'Weg', 'slug' => 'konto-weg', 'enabled' => false]);
        $threadPostId = $this->insert('post', ['user_id' => $this->userId, 'thread_id' => $withdrawnThreadId, 'message' => 'Im zurueckgezogenen Thema', 'datetime' => self::NOW, 'enabled' => true]);
        $this->connection->executeStatement("UPDATE photo SET description = 'Text' WHERE user_id = :user", ['user' => $this->userId]);
        $this->insert('post_report', ['post_id' => $reportedPostId, 'reason' => 'SPAM', 'createdat' => self::NOW, 'status' => 'OPEN']);
        $estimateId = $this->insert('ride_estimate', ['user_id' => $this->userId, 'ride_id' => $this->rideId, 'estimatedparticipants' => 100, 'latitude' => 53.5, 'longitude' => 9.9]);
        $tokenId = $this->insert('api_token', ['user_id' => $this->userId, 'name' => 'n', 'purpose' => 'p', 'token_hash' => str_repeat('a', 64), 'token_hint' => 'aaaa', 'requested_scopes' => '[]', 'granted_scopes' => '[]', 'created_at' => self::NOW]);
        $this->insert('api_access_log', ['api_token_id' => $tokenId, 'created_at' => self::NOW, 'method' => 'GET', 'path' => '/api/ride', 'status' => 200, 'duration_ms' => 1, 'ip' => '192.0.2.0']);
        $this->insert('activity', ['user_id' => $this->userId, 'startedat' => self::NOW, 'timezone' => 'UTC', 'sport' => 'ride', 'distance' => 1, 'elapsedseconds' => 1, 'movingseconds' => 1, 'filename' => 'x.gpx', 'filehash' => str_repeat('b', 40), 'source' => 'upload', 'createdat' => self::NOW]);
        $this->insert('planned_route', ['user_id' => $this->userId, 'title' => 'Zuhause', 'polyline' => 'abc', 'distance' => 1, 'source' => 'editor', 'createdat' => self::NOW, 'updatedat' => self::NOW]);
        $this->insert('participation', ['user_id' => $this->userId, 'ride_id' => $this->rideId, 'datetime' => self::NOW, 'goingyes' => true, 'goingmaybe' => false, 'goingno' => false, 'duplicate' => false]);
        $this->connection->executeStatement('UPDATE ride SET participationsnumberyes = 9999 WHERE id = :ride', ['ride' => $this->rideId]);
        $this->connection->insert('oauth2_client', ['identifier' => 'konto-test', 'name' => 'App', 'active' => 'true']);
        $this->connection->insert('oauth2_access_token', ['identifier' => 'konto-test-token', 'expiry' => self::NOW, 'useridentifier' => TokenSubject::allOf($user)[0], 'revoked' => 'false', 'client' => 'konto-test']);
        $this->connection->insert('oauth2_refresh_token', ['identifier' => 'konto-test-refresh', 'expiry' => self::NOW, 'revoked' => 'false', 'access_token' => 'konto-test-token']);

        $tracks = $this->trackFilesystem();
        $tracks->write('konto-test.gpx', 'gpx');
        $tracks->write('konto-test-hidden.gpx', 'gpx');
        $indexKey = $this->rememberPointIndex($trackId, 'konto-test.gpx');
        $activities = self::getContainer()->get('oneup_flysystem.flysystem_activity_filesystem');
        $activities->write($this->userId . '/bb/test.gpx', 'gpx');
        $visiblePhoto = $this->photoFile('konto-test.jpg');
        $hiddenPhoto = $this->photoFile('konto-test-hidden.jpg');

        $this->deleter()->delete($user);

        self::assertFalse($this->connection->fetchOne('SELECT id FROM app_user WHERE id = :id', ['id' => $this->userId]));

        foreach (AccountDeleter::DELETED as $table) {
            self::assertSame(0, (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE user_id = :user', $table), ['user' => $this->userId]), $table);
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM api_access_log WHERE api_token_id = :id', ['id' => $tokenId]));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM oauth2_access_token WHERE identifier = 'konto-test-token'"));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM oauth2_refresh_token WHERE identifier = 'konto-test-refresh'"));
        self::assertLessThan(9999, (int) $this->connection->fetchOne('SELECT participationsnumberyes FROM ride WHERE id = :id', ['id' => $this->rideId]));

        // Oeffentlicher Track: Verlauf und Laenge bleiben, Name und Datei nicht.
        $track = $this->row('track', $trackId);
        self::assertNull($track['user_id']);
        self::assertNull($track['username']);
        self::assertNull($track['stravaactitityid']);
        self::assertNull($track['trackfilename']);
        self::assertTrue($track['enabled']);
        self::assertSame(12.5, (float) $track['distance']);
        self::assertSame(1, $this->polylines($trackId));
        self::assertFalse($tracks->fileExists('konto-test.gpx'));
        self::assertFalse(self::getContainer()->get('cache.app')->hasItem($indexKey));

        // Der ausgeblendete verliert auch den Verlauf.
        self::assertSame(0, $this->polylines($hiddenTrackId));
        self::assertNotNull($this->row('track', $hiddenTrackId)['purged_at']);
        self::assertFalse($tracks->fileExists('konto-test-hidden.gpx'));

        $photo = $this->row('photo', $photoId);
        self::assertNull($photo['user_id']);
        self::assertTrue($photo['enabled']);
        self::assertNotNull($photo['latitude']);
        self::assertFileExists($visiblePhoto);
        self::assertSame('Text', $photo['description']);
        self::assertNull($this->row('photo', $hiddenPhotoId)['latitude']);
        self::assertNull($this->row('photo', $hiddenPhotoId)['description']);
        self::assertFileDoesNotExist($hiddenPhoto);

        $post = $this->row('post', $postId);
        self::assertNull($post['user_id']);
        self::assertNull($post['latitude']);
        self::assertSame('Schoene Tour', $post['message']);
        self::assertSame('', $this->row('post', $withdrawnPostId)['message']);
        self::assertSame('', $this->row('post', $threadPostId)['message']);
        self::assertSame('Gemeldet', $this->row('post', $reportedPostId)['message']);

        $estimate = $this->row('ride_estimate', $estimateId);
        self::assertNull($estimate['user_id']);
        self::assertNull($estimate['latitude']);
        self::assertSame(100, $estimate['estimatedparticipants']);

        self::assertFalse($activities->directoryExists((string) $this->userId));
    }

    public function testGuestsKeepSeeingBlurredPhotosOnly(): void
    {
        $this->connection->executeStatement('UPDATE app_user SET blurgalleries = true WHERE id = :id', ['id' => $this->userId]);
        $photoId = $this->photo('konto-test-blur.jpg', enabled: true);

        $this->deleter()->delete($this->user());

        $photo = $this->entityManager->find(Photo::class, $photoId);
        self::assertInstanceOf(Photo::class, $photo);
        self::assertNull($photo->getUser());
        self::assertTrue($photo->isBlurredForGuests());
    }

    public function testAFileSharedWithAnotherTrackStays(): void
    {
        $this->insert('track', ['user_id' => $this->userId, 'ride_id' => $this->rideId, 'enabled' => true, 'deleted' => false, 'reviewed' => true, 'trackfilename' => 'konto-test-shared.gpx']);
        $this->insert('track', ['ride_id' => $this->rideId, 'enabled' => true, 'deleted' => false, 'reviewed' => true, 'trackfilename' => 'konto-test-shared.gpx']);
        $tracks = $this->trackFilesystem();
        $tracks->write('konto-test-shared.gpx', 'gpx');

        try {
            $this->deleter()->delete($this->user());

            self::assertTrue($tracks->fileExists('konto-test-shared.gpx'));
        } finally {
            $tracks->delete('konto-test-shared.gpx');
        }
    }

    public function testNothingChangesAndNoFileGoesWhenTheTransactionFails(): void
    {
        $trackId = $this->insert('track', ['user_id' => $this->userId, 'ride_id' => $this->rideId, 'enabled' => true, 'deleted' => false, 'reviewed' => true, 'trackfilename' => 'konto-test-rollback.gpx']);
        $tracks = $this->trackFilesystem();
        $tracks->write('konto-test-rollback.gpx', 'gpx');
        // Ein Verweis, den der Loescher nicht kennt.
        $this->connection->executeStatement('CREATE TABLE account_test_reference (user_id INT NOT NULL REFERENCES app_user (id))');
        $this->connection->insert('account_test_reference', ['user_id' => $this->userId]);

        try {
            $this->deleter()->delete($this->user());
            self::fail('Deleting must fail.');
        } catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) {
            self::assertSame($this->userId, $this->row('track', $trackId)['user_id']);
            self::assertTrue($tracks->fileExists('konto-test-rollback.gpx'));
        } finally {
            $tracks->delete('konto-test-rollback.gpx');
        }
    }

    private function deleter(): AccountDeleter
    {
        return self::getContainer()->get(AccountDeleter::class);
    }

    private function user(): User
    {
        $this->entityManager->clear();
        $user = $this->entityManager->find(User::class, $this->userId);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function trackFilesystem(): FilesystemOperator
    {
        return self::getContainer()->get('oneup_flysystem.flysystem_track_track_filesystem');
    }

    /** Legt an, was GpxService sich zu einer Datei merkt, und gibt den Schluessel zurueck. */
    private function rememberPointIndex(int $trackId, string $filename): string
    {
        $path = self::getContainer()->getParameter('upload_destination.track') . '/' . $filename;
        $key = sprintf('gpx_point_index_1_%d_%s_%d_%d', $trackId, sha1($filename), filemtime($path), filesize($path));
        $cache = self::getContainer()->get('cache.app');
        $cache->save($cache->getItem($key)->set('index'));

        return $key;
    }

    private function photo(string $imageName, bool $enabled): int
    {
        return $this->insert('photo', ['user_id' => $this->userId, 'ride_id' => $this->rideId, 'imagename' => $imageName, 'enabled' => $enabled, 'deleted' => false, 'creationdatetime' => self::NOW, 'updatedat' => self::NOW, 'exifcreationdate' => self::NOW, 'latitude' => 53.5, 'longitude' => 9.9]);
    }

    private function photoFile(string $imageName): string
    {
        $file = self::getContainer()->getParameter('upload_destination.photo') . '/' . $imageName;

        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }

        file_put_contents($file, 'image');
        $this->createdFiles[] = $file;

        return $file;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function insert(string $table, array $values): int
    {
        return (int) $this->connection->fetchOne(
            sprintf('INSERT INTO %s (%s) VALUES (:%s) RETURNING id', $table, implode(', ', array_keys($values)), implode(', :', array_keys($values))),
            array_map(static fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value, $values),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $table, int $id): array
    {
        $row = $this->connection->fetchAssociative(sprintf('SELECT * FROM %s WHERE id = :id', $table), ['id' => $id]);
        self::assertIsArray($row);

        return $row;
    }

    private function polylines(int $trackId): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM track_polyline WHERE track_id = :id', ['id' => $trackId]);
    }
}
