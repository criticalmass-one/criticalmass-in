<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Merkt sich, ob die Moderation ein Foto ausgeblendet hat. Bisher teilten sich
 * Moderation und Hochladende das Flag `enabled`, und der Hochladende konnte ein
 * vom Admin ausgeblendetes Foto wieder einschalten (Fund F25).
 */
final class Version20261221180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add photo.hiddenByModeration';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE photo ADD hiddenByModeration BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE photo DROP hiddenByModeration');
    }
}
