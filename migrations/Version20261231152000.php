<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Merkt sich, dass die Administration einen Track ausgeblendet hat, analog zu
 * photo.hiddenByModeration. Bestehende Zeilen gelten als vom Konto ausgeblendet; der
 * bisherige Code schreibt die Spalte nicht und bekommt die Vorgabe.
 */
final class Version20261231152000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add track.hidden_by_moderation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE track ADD hidden_by_moderation BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE track DROP hidden_by_moderation');
    }
}
