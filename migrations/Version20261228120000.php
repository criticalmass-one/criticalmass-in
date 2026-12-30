<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Geplante Routen merken sich neben dem Radprofil die Streckenfuehrung, mit der ihre
 * Abschnitte gerechnet wurden. Bestehende Routen bleiben ohne Angabe; das gilt als
 * "ausgewogen".
 */
final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the routing preference to planned routes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE planned_route ADD preference VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE planned_route DROP preference');
    }
}
