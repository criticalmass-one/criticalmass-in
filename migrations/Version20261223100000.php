<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add activity.powerCurve';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE activity ADD powerCurve JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE activity DROP powerCurve');
    }
}
