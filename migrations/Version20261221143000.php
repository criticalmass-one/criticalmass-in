<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Die Liip-Loader fragen bei jedem Cache-Fehlschlag, ob ein Dateiname das
 * aktuelle Bild eines Fotos ist (PhotoImageAccessPolicy). Ohne Index waere das
 * ein Durchlauf ueber die ganze Fototabelle je unbekanntem Pfad.
 */
final class Version20261221143000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index photo.imageName for the guarded Liip loader';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX photo_image_name_index ON photo (imageName)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX photo_image_name_index');
    }
}
