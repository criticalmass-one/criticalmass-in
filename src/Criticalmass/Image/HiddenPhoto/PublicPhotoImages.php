<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Fragt per DBAL, ob ein Dateiname das aktuelle Bild eines oeffentlichen Fotos
 * ist. Nicht ueber das ORM: Dessen Identity Map haelt im selben Prozess den
 * Stand der ersten Abfrage.
 */
class PublicPhotoImages
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function contains(string $name): bool
    {
        $found = $this->connection->fetchOne(
            'SELECT 1 FROM photo p LEFT JOIN ride r ON r.id = p.ride_id
             LEFT JOIN city c ON c.id = COALESCE(r.city_id, p.city_id)
             WHERE p.imagename = :name AND p.enabled = :yes AND p.deleted = :no
               AND (r.id IS NULL OR r.restrictedphotoaccess IS NULL OR r.restrictedphotoaccess = :no)
               AND (c.id IS NULL OR c.enabled IS NULL OR c.enabled = :yes)',
            ['name' => $name, 'yes' => true, 'no' => false],
            ['yes' => ParameterType::BOOLEAN, 'no' => ParameterType::BOOLEAN],
        );

        return false !== $found;
    }
}
