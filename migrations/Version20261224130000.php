<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Je Konto und Tour nur noch eine Teilnahme.
 *
 * Vorhandene Mehrfachzeilen bleiben erhalten: Die aelteste gilt, denn sie hat die
 * Tourseite bisher in der Regel angezeigt und geaendert, eine spaetere Antwort steht
 * also dort. Die uebrigen werden als duplicate markiert und fallen aus dem
 * Unique-Index und allen Zaehlern.
 */
final class Version20261224130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark duplicate participations and make them unique per user and ride';
    }

    public function up(Schema $schema): void
    {
        // Die Sperre des ALTER TABLE haelt bis zum Ende der Transaktion, dazwischen kommt also keine Zeile hinzu.
        $this->addSql('ALTER TABLE participation ADD duplicate BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('UPDATE participation p SET duplicate = true WHERE EXISTS (SELECT 1 FROM participation n WHERE n.user_id = p.user_id AND n.ride_id = p.ride_id AND n.id < p.id)');
        $this->addSql('CREATE UNIQUE INDEX participation_user_ride_unique ON participation (user_id, ride_id) WHERE (duplicate = false)');

        // Zaehler der betroffenen Touren neu bilden, wie RideParticipationCalculator.
        $this->addSql(<<<'SQL'
            UPDATE ride r SET participationsnumberyes = c.yes, participationsnumbermaybe = c.maybe, participationsnumberno = c.no
            FROM (
                SELECT ride_id,
                    count(*) FILTER (WHERE NOT duplicate AND goingyes AND NOT goingmaybe AND NOT goingno) AS yes,
                    count(*) FILTER (WHERE NOT duplicate AND NOT goingyes AND goingmaybe AND NOT goingno) AS maybe,
                    count(*) FILTER (WHERE NOT duplicate AND NOT goingyes AND NOT goingmaybe AND goingno) AS no
                FROM participation
                GROUP BY ride_id
                HAVING bool_or(duplicate)
            ) c
            WHERE c.ride_id = r.id
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX participation_user_ride_unique');
        $this->addSql('ALTER TABLE participation DROP duplicate');
    }
}
