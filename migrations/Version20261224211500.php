<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Teilnehmerschaetzungen haben im MCP-Server ein eigenes Leserecht, vorher
 * gehoerten sie zu ride:read. Registrierte Apps duerfen es deshalb anfragen; sonst
 * scheiterten sie beim erneuten Verbinden an invalid_scope. Ausgestellte Tokens
 * aendern sich nicht, das Recht gibt es erst mit einer neuen Zustimmung.
 */
final class Version20261224211500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow registered OAuth2 clients to request estimate:read';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE oauth2_client SET scopes = scopes || ' estimate:read' WHERE ' ' || scopes || ' ' LIKE '% ride:read %' AND ' ' || scopes || ' ' NOT LIKE '% estimate:read %'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE oauth2_client SET scopes = TRIM(REPLACE(' ' || scopes || ' ', ' estimate:read ', ' ')) WHERE ' ' || scopes || ' ' LIKE '% ride:read %'");
    }
}
