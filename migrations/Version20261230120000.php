<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Merkt sich, wann ein Track oder Foto entfernt wurde und wann seine Dateien geloescht
 * sind (Issues #1713, #1711).
 *
 * Fuer schon geloeschte Inhalte beginnt die Frist mit dieser Migration. Nur ausgeblendete
 * bekommen keinen Zeitpunkt: Im Bestand laesst sich nicht erkennen, ob der Eigentuemer, der
 * Upload oder die Moderation sie ausgeblendet hat.
 */
final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember when tracks and photos were removed and when their files were purged';
    }

    public function up(Schema $schema): void
    {
        foreach (['track', 'photo'] as $table) {
            $this->addSql(sprintf('ALTER TABLE %s ADD removed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL', $table));
            $this->addSql(sprintf('ALTER TABLE %s ADD purged_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL', $table));
            $this->addSql(sprintf("UPDATE %s SET removed_at = CURRENT_TIMESTAMP AT TIME ZONE 'UTC' WHERE deleted = true", $table));
        }

        // Behaelt die Einstellung "Galerien verschwommen", wenn das Konto geloescht wird (#1711).
        $this->addSql('ALTER TABLE photo ADD blurred_without_owner BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE photo DROP blurred_without_owner');

        foreach (['track', 'photo'] as $table) {
            $this->addSql(sprintf('ALTER TABLE %s DROP removed_at', $table));
            $this->addSql(sprintf('ALTER TABLE %s DROP purged_at', $table));
        }
    }
}
