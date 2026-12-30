<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Jede Mailadresse gehoert hoechstens einem Konto, unabhaengig von Gross- und
 * Kleinschreibung (Issue #1703). Konten ohne Adresse bleiben beliebig viele moeglich.
 *
 * Doctrine kennt keine Ausdrucksindizes und laesst sie in Ruhe, deshalb steht der
 * Index nur hier. Gibt es noch doppelte Adressen, bricht die Migration ab, ohne etwas
 * zu aendern; sie muessen dann zuerst von Hand geklaert werden.
 */
final class Version20261230010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Make account mail addresses unique regardless of case';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Ausdrucksindizes gibt es hier nur auf PostgreSQL.'
        );

        $this->addSql("CREATE UNIQUE INDEX app_user_email_lower_unique ON app_user (LOWER(email)) WHERE email <> ''");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX app_user_email_lower_unique');
    }
}
