<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sicherheitsstempel je Konto: steckt in Remember-me-Cookies und Sitzungen und
 * erneuert sich bei Mailwechsel, geloeschtem Passkey, getrennter OAuth-Verbindung
 * und „Auf anderen Geraeten abmelden“. NULL bedeutet „nie erneuert“; bestehende
 * Cookies und Sitzungen bleiben damit gueltig.
 */
final class Version20261221183700 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add app_user.security_stamp';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user ADD security_stamp VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_user DROP security_stamp');
    }
}
