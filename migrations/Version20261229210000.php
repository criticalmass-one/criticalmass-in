<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Raeumliche Indizes fuer die beiden Umkreissuchen ueber geography (Issue #1141):
 * CityRepository::findNearCities() und RideRepository::findRidesForLocation().
 *
 * Die GiST-Indizes auf coordinates selbst helfen dort nicht: Sie gelten fuer den Typ
 * geometry, gefragt wird aber nach coordinates::geography. Ein Index auf genau diesen
 * Ausdruck passt. Doctrine kennt keine Ausdrucksindizes und laesst sie in Ruhe
 * (schema:update schlaegt nichts vor), deshalb stehen sie nur hier.
 *
 * Bei rund 28.000 Touren dauert das Anlegen etwa eine Zehntelsekunde; so lange warten
 * Schreibzugriffe, Lesen geht weiter.
 */
final class Version20261229210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add geography indexes for the nearby searches on city and ride';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Raeumliche Indizes gibt es nur mit PostGIS.'
        );

        foreach (['city', 'ride'] as $table) {
            $this->addSql(sprintf('CREATE INDEX %1$s_coordinates_geography_gist ON %1$s USING gist ((coordinates::geography))', $table));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['city', 'ride'] as $table) {
            $this->addSql(sprintf('DROP INDEX %s_coordinates_geography_gist', $table));
        }
    }
}
