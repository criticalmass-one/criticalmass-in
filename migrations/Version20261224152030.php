<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Zeitpunkt, seit dem ein Konto gesperrt ist. NULL: nicht gesperrt.
 */
final class Version20261224152030 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add app_user.blocked_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD blocked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP blocked_at');
    }
}
