<?php declare(strict_types=1);

namespace App\Criticalmass\StaticMap;

use Doctrine\DBAL\Connection;

/**
 * Merkt sich, welche Kartenbilder einer Strecke bei maps.jetzt liegen, in jeder Farbe, und
 * welche davon noch zu entfernen sind. Ohne EntityManager: Die Aufrufe kommen aus dem
 * postFlush und beim Zeichnen einer Seite, dort darf nichts anderes mitgeschrieben werden.
 */
class StaticMapImageRegistry
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /** Ein bestelltes Bild. Ist es schon zurueckgezogen, bleibt es dabei. */
    public function remember(string $cacheKey, string $routeHash, string $filename): void
    {
        $this->connection->executeStatement(
            'INSERT INTO static_map_image (cache_key, route_hash, filename, attempts) VALUES (:key, :hash, :filename, 0)
             ON CONFLICT (cache_key) DO UPDATE SET filename = EXCLUDED.filename, payload = NULL',
            ['key' => $cacheKey, 'hash' => $routeHash, 'filename' => $filename],
        );
    }

    /**
     * Alle Bilder der Strecke sollen weg, auch ein noch nicht vermerktes.
     *
     * @param string $payload womit sich die Adresse erfragen laesst
     *
     * @return list<string> die Schluessel aller betroffenen Bilder
     */
    public function withdraw(string $cacheKey, string $routeHash, string $payload): array
    {
        $this->connection->executeStatement(
            'INSERT INTO static_map_image (cache_key, route_hash, payload, attempts) VALUES (:key, :hash, :payload, 0) ON CONFLICT (cache_key) DO NOTHING',
            ['key' => $cacheKey, 'hash' => $routeHash, 'payload' => $payload],
        );

        /** @var list<string> $keys */
        $keys = $this->connection->fetchFirstColumn(
            "UPDATE static_map_image SET withdrawn_at = COALESCE(withdrawn_at, now() AT TIME ZONE 'UTC'), attempts = 0 WHERE route_hash = :hash RETURNING cache_key",
            ['hash' => $routeHash],
        );

        return $keys;
    }

    /**
     * Die Strecke ist wieder zu sehen.
     *
     * @return list<string> die Schluessel aller betroffenen Bilder
     */
    public function restore(string $routeHash): array
    {
        /** @var list<string> $keys */
        $keys = $this->connection->fetchFirstColumn(
            'UPDATE static_map_image SET withdrawn_at = NULL, attempts = 0 WHERE route_hash = :hash RETURNING cache_key',
            ['hash' => $routeHash],
        );
        $this->connection->executeStatement('DELETE FROM static_map_image WHERE route_hash = :hash AND filename IS NULL', ['hash' => $routeHash]);

        return $keys;
    }

    /**
     * Noch zu entfernende Bilder, die mit den wenigsten Versuchen zuerst.
     *
     * @return list<array{cache_key: string, route_hash: string, filename: ?string, payload: ?string}>
     */
    public function findWithdrawn(int $limit): array
    {
        /** @var list<array{cache_key: string, route_hash: string, filename: ?string, payload: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT cache_key, route_hash, filename, payload FROM static_map_image WHERE withdrawn_at IS NOT NULL ORDER BY attempts, withdrawn_at, cache_key LIMIT ' . $limit,
        );

        return $rows;
    }

    public function countWithdrawn(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM static_map_image WHERE withdrawn_at IS NOT NULL');
    }

    /** Das Bild ist entfernt. */
    public function forget(string $cacheKey): void
    {
        $this->connection->executeStatement('DELETE FROM static_map_image WHERE cache_key = :key AND withdrawn_at IS NOT NULL', ['key' => $cacheKey]);
    }

    public function countAttempt(string $cacheKey): void
    {
        $this->connection->executeStatement('UPDATE static_map_image SET attempts = attempts + 1 WHERE cache_key = :key', ['key' => $cacheKey]);
    }
}
