<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Hält fest, warum der Zuordner einen hochgeladenen Track welcher Tour vorschlug
 * (Abstand zum Treffpunkt, Uhrzeit, Kilometer danach), damit die Prüfseite es zeigen kann.
 */
final class Version20261207190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add track_candidate.matchInfo';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE track_candidate ADD matchInfo JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE track_candidate DROP matchInfo');
    }
}
