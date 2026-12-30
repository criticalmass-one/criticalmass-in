<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Verzeichnis der bei maps.jetzt bestellten Kartenbilder (StaticMapImageRegistry). Eine neue,
 * leere Tabelle; der bisherige Code beruehrt sie nicht. Vor dem neuen Code ausfuehren.
 */
final class Version20261231130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep a registry of the map images ordered for tracks';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE static_map_image (cache_key VARCHAR(64) NOT NULL, route_hash VARCHAR(32) NOT NULL, filename VARCHAR(255) DEFAULT NULL, payload TEXT DEFAULT NULL, withdrawn_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, attempts INT DEFAULT 0 NOT NULL, PRIMARY KEY (cache_key))');
        $this->addSql('CREATE INDEX static_map_image_route_idx ON static_map_image (route_hash)');
        $this->addSql('CREATE INDEX static_map_image_withdrawn_idx ON static_map_image (withdrawn_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE static_map_image');
    }
}
