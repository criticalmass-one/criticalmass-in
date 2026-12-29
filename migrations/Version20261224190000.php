<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Variante eines API-Tokens (ApiTokenVariant). Die Spalte hat eine Vorgabe,
 * damit bestehende Tokens bleiben, was sie sind, und aelterer Code weiter
 * Tokens anlegen kann.
 */
final class Version20261224190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add variant to api_token';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE api_token ADD variant VARCHAR(20) DEFAULT 'read_write' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_token DROP variant');
    }
}
