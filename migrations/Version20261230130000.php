<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Entfernt track.username, die Kopie des Benutzernamens vom Tag des Hochladens (#1710).
 * Angezeigt wird der Name des Kontos (Track::getUsername()), die Kopie liest nichts mehr.
 *
 * Nicht umkehrbar: down() legt die Spalte leer wieder an. Auch bei Tracks ohne Konto
 * faellt der alte Name weg, `up` nennt vorher beide Zahlen.
 *
 * Erst ausfuehren, wenn der neue Code laeuft: Der alte liest die Spalte bei jeder
 * Abfrage von Tracks mit.
 */
final class Version20261230130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Clear and drop the copied username of tracks';
    }

    public function up(Schema $schema): void
    {
        $stored = $this->connection->fetchAssociative(
            'SELECT count(*) AS total, count(*) FILTER (WHERE user_id IS NULL) AS orphaned FROM track WHERE username IS NOT NULL'
        );

        $this->write(sprintf(
            'track.username: %d gespeicherte Namen entfallen, davon %d an Tracks ohne Konto.',
            $stored['total'] ?? 0,
            $stored['orphaned'] ?? 0
        ));

        // DROP COLUMN allein laesst die Werte in den Zeilen auf der Platte stehen. Nach dem
        // UPDATE raeumt das naechste VACUUM sie weg.
        $this->addSql('UPDATE track SET username = NULL WHERE username IS NOT NULL');
        $this->addSql('ALTER TABLE track DROP username');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE track ADD username VARCHAR(255) DEFAULT NULL');
    }
}
