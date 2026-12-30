<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Jeder Stadt-Slug nur einmal. Doppelte raeumt die Migration nicht auf, sie bricht
 * ab und nennt sie; welche Zeile bleibt, ist von Hand zu entscheiden.
 *
 * Vorab pruefen, nur lesend:
 *
 *   SELECT s.slug, count(*) OVER (PARTITION BY s.slug) AS anzahl, s.id, s.city_id, c.city,
 *          c.enabled, c.main_slug_id = s.id AS hauptslug
 *     FROM cityslug s LEFT JOIN city c ON c.id = s.city_id
 *    WHERE s.slug = '' OR s.slug IS NULL OR s.city_id IS NULL
 *       OR s.slug IN (SELECT slug FROM cityslug GROUP BY slug HAVING count(*) > 1)
 *    ORDER BY s.slug, s.id;
 *
 * Nur doppelte Slugs halten die Migration auf. Leere, fehlende und solche ohne Stadt
 * zeigt die Abfrage mit, weil sie ebenfalls Aufmerksamkeit brauchen.
 */
final class Version20261231140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Make city slugs unique';
    }

    public function up(Schema $schema): void
    {
        $duplicates = $this->connection->fetchAllKeyValue(
            "SELECT slug, string_agg(id::text, ', ' ORDER BY id) FROM cityslug WHERE slug IS NOT NULL GROUP BY slug HAVING count(*) > 1 ORDER BY slug"
        );

        $this->abortIf([] !== $duplicates, sprintf(
            'Doppelte Stadt-Slugs, bitte erst von Hand klären (Slug: IDs in cityslug): %s',
            implode('; ', array_map(static fn (string $slug, string $ids): string => sprintf('"%s": %s', $slug, $ids), array_map('strval', array_keys($duplicates)), $duplicates)),
        ));

        $this->addSql('CREATE UNIQUE INDEX cityslug_slug_unique ON cityslug (slug)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX cityslug_slug_unique');
    }
}
