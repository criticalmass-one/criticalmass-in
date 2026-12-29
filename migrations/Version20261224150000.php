<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Hält an einem Routenverlauf fest, wann er deaktiviert wurde und von welchem Konto.
 * Beide Spalten dürfen leer sein; bei älteren Zeilen bleiben sie es.
 */
final class Version20261224150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record when and by whom a ride route was disabled';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ride_route ADD disabledAt TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE ride_route ADD disabled_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE ride_route ADD CONSTRAINT FK_55E7AA691688BE50 FOREIGN KEY (disabled_by_id) REFERENCES app_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_55E7AA691688BE50 ON ride_route (disabled_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ride_route DROP CONSTRAINT FK_55E7AA691688BE50');
        $this->addSql('DROP INDEX IDX_55E7AA691688BE50');
        $this->addSql('ALTER TABLE ride_route DROP disabledAt');
        $this->addSql('ALTER TABLE ride_route DROP disabled_by_id');
    }
}
