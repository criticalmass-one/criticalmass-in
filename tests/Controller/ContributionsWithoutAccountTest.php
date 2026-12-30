<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Profile\AccountDeletion\AccountDeleter;
use App\Criticalmass\Timeline\CachedTimeline;
use App\Design\DesignChoice;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Controller\V2\AbstractV2TestCase;

/**
 * Beitraege geloeschter Konten (#1711): Jede Seite, die Beitraege zeigt, kommt ohne
 * Namen aus. Dafuer verlieren hier alle Beitraege der Fixtures ihr Konto.
 */
final class ContributionsWithoutAccountTest extends AbstractV2TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->em()->getConnection();
        $board = $connection->fetchOne('SELECT id FROM board ORDER BY id LIMIT 1');
        $city = $connection->fetchOne("SELECT city_id FROM cityslug WHERE slug = 'hamburg'");

        foreach (['board' => ['board_id' => $board], 'city' => ['city_id' => $city]] as $name => $target) {
            $column = array_key_first($target);
            $thread = $connection->fetchOne(sprintf("INSERT INTO thread (%s, title, slug, enabled, postnumber) VALUES (:target, 'Anonymes Thema', :slug, true, 1) RETURNING id", $column), ['target' => $target[$column], 'slug' => 'anonym-' . $name]);
            $post = $connection->fetchOne("INSERT INTO post (thread_id, message, datetime, enabled) VALUES (:thread, 'Beitrag ohne Konto', now(), true) RETURNING id", ['thread' => $thread]);
            $connection->executeStatement('UPDATE thread SET firstpost_id = :post, lastpost_id = :post WHERE id = :thread', ['post' => $post, 'thread' => $thread]);
            $connection->executeStatement(sprintf('UPDATE %s SET lastthread_id = :thread, threadnumber = 1, postnumber = 1 WHERE id = :id', $name), ['thread' => $thread, 'id' => $target[$column]]);
        }

        // In das Fenster der Timeline; Tracks ohne Datei und Zuschnitt, wie nach dem Loeschen eines Kontos.
        $connection->executeStatement("UPDATE track SET creationdatetime = now() - interval '1 hour', trackfilename = NULL, tracksize = NULL, trackmimetype = NULL, startpoint = NULL, endpoint = NULL, latlnglist = NULL, linestring = NULL, app = NULL, username = NULL");
        $connection->executeStatement("UPDATE photo SET creationdatetime = now() - interval '1 hour'");
        $connection->executeStatement("UPDATE post SET datetime = now() - interval '1 hour'");
        $connection->executeStatement("INSERT INTO post (photo_id, message, datetime, enabled) SELECT id, 'Kommentar ohne Konto', now() - interval '1 hour', true FROM photo WHERE enabled AND NOT deleted");

        foreach (AccountDeleter::ANONYMIZED as $table => $columns) {
            foreach ($columns as $column) {
                $connection->executeStatement(sprintf('UPDATE %s SET %s = NULL', $table, $column));
            }
        }

        CachedTimeline::clearCache();
        $this->em()->clear();
    }

    protected function tearDown(): void
    {
        CachedTimeline::clearCache();

        parent::tearDown();
    }

    #[TestWith([DesignChoice::V1, null])]
    #[TestWith([DesignChoice::V1, self::USER])]
    #[TestWith([DesignChoice::V1, self::ADMIN])]
    #[TestWith([DesignChoice::V2, null])]
    #[TestWith([DesignChoice::V2, self::USER])]
    #[TestWith([DesignChoice::V2, self::ADMIN])]
    public function testPagesWorkWithoutAnAccount(string $design, ?string $email): void
    {
        $this->useDesign($design);

        if (null !== $email) {
            $this->loginAs($this->client, $email);
        }

        foreach ($this->pages(null === $email, self::ADMIN === $email) as $path) {
            $this->client->request('GET', $path);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $path . ': ' . $this->client->getCrawler()->filter('title')->text(''));
        }
    }

    public function testTheApiWorksWithoutAnAccount(): void
    {
        $ride = $this->rideAddress();

        foreach (['/api/track', '/api/photo', '/api/post', '/api/ride', '/api/city', '/api' . $ride . '/estimates', '/api' . $ride . '/listTracks', '/api' . $ride . '/listPhotos'] as $path) {
            $this->client->request('GET', $path);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), $path);
        }
    }

    /**
     * @return list<string>
     */
    private function pages(bool $guest, bool $admin): array
    {
        $connection = $this->em()->getConnection();
        $pages = ['/', '/boards/overview', '/boards/general', '/boards/general/thread/anonym-board', '/hamburg/thread/anonym-city', '/hamburg/listthreads', '/boards/search?q=Beitrag', '/hamburg', '/hamburg/galleries', '/hamburg/tracks', '/city/gallery'];

        foreach ($connection->fetchFirstColumn('SELECT DISTINCT ride_id FROM track UNION SELECT ride_id FROM photo UNION SELECT ride_id FROM post WHERE ride_id IS NOT NULL UNION SELECT ride_id FROM ride_estimate') as $rideId) {
            $pages[] = $this->rideAddress((int) $rideId);
        }

        foreach ($connection->fetchAllAssociative('SELECT id, ride_id FROM photo WHERE enabled AND NOT deleted') as $photo) {
            $pages[] = sprintf('%s/photo/%d', $this->rideAddress((int) $photo['ride_id']), $photo['id']);
            $pages[] = $this->rideAddress((int) $photo['ride_id']) . '/listphotos';
        }

        if ($admin) {
            $pages[] = '/moderation/fotos';

            foreach ($connection->fetchFirstColumn('SELECT id FROM track WHERE enabled AND NOT deleted') as $trackId) {
                $pages[] = '/track/view/' . $trackId;
            }
        }

        // Die Einladung zum Anmelden ist hier nicht Gegenstand.
        return array_values(array_unique($guest ? array_filter($pages, static fn (string $page): bool => !str_starts_with($page, '/city/gallery')) : $pages));
    }

    private function rideAddress(?int $rideId = null): string
    {
        $row = $this->em()->getConnection()->fetchAssociative(
            'SELECT s.slug, r.slug AS rideslug, r.datetime, c.timezone FROM ride r JOIN city c ON c.id = r.city_id JOIN cityslug s ON s.id = c.main_slug_id WHERE r.id = COALESCE(:ride, (SELECT MIN(ride_id) FROM track))',
            ['ride' => $rideId],
        );
        self::assertIsArray($row);
        $date = (new \DateTimeImmutable($row['datetime'], new \DateTimeZone('UTC')))->format('Y-m-d');

        return sprintf('/%s/%s', $row['slug'], $row['rideslug'] ?? $date);
    }
}
