<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Merkt sich, ob die Administration eine Tour abgesagt oder einen Zyklus
 * beendet hat, analog zu photo.hiddenByModeration. Beide Spalten haben einen
 * Vorgabewert, der bisherige Code laeuft mit ihnen weiter.
 */
final class Version20261224150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add ride.disabledByModeration and city_cycle.disabledByModeration';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ride ADD disabledByModeration BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE city_cycle ADD disabledByModeration BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ride DROP disabledByModeration');
        $this->addSql('ALTER TABLE city_cycle DROP disabledByModeration');
    }
}
