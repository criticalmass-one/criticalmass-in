<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

use App\Entity\Photo;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Fragt per DBAL, ob eine Bildfassung oeffentlich liegen darf: Der Dateiname ist
 * das aktuelle Bild eines oeffentlichen Fotos, und verschwimmen dessen Fotos vor
 * Gaesten, ist es die verschwommene Fassung (wie {@see Photo::isRenditionPublic()}).
 *
 * Nicht ueber das ORM: Dessen Identity Map haelt im selben Prozess den Stand der
 * ersten Abfrage.
 */
class PublicPhotoImages
{
    private const string FROM = 'FROM photo p LEFT JOIN ride r ON r.id = p.ride_id LEFT JOIN app_user u ON u.id = p.user_id
        LEFT JOIN city c ON c.id = COALESCE(r.city_id, p.city_id)
        WHERE p.enabled = :yes AND p.deleted = :no
          AND (r.id IS NULL OR r.restrictedphotoaccess IS NULL OR r.restrictedphotoaccess = :no)
          AND (c.id IS NULL OR c.enabled IS NULL OR c.enabled = :yes)';

    private const string NOT_BLURRED = ' AND ((u.id IS NULL AND p.blurred_without_owner = :no)
        OR (u.id IS NOT NULL AND (u.blurgalleries IS NULL OR u.blurgalleries = :no)))';

    private const array TYPES = ['yes' => ParameterType::BOOLEAN, 'no' => ParameterType::BOOLEAN];

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * Fragt jedes Mal die Datenbank.
     *
     * @phpstan-impure
     */
    public function contains(string $name, string $filter): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 ' . self::conditions($filter) . ' AND p.imagename = :name',
            ['name' => $name, 'yes' => true, 'no' => false],
            self::TYPES,
        );
    }

    /**
     * Sind die Dateien dieses Namens endgueltig geloescht? Nein, solange ihn noch ein
     * Foto traegt, dessen Dateien bleiben sollen, und bei unbekannten Namen.
     *
     * @phpstan-impure
     */
    public function isPurged(string $name): bool
    {
        return true === $this->connection->fetchOne(
            'SELECT COUNT(*) > 0 AND COUNT(*) = COUNT(purged_at) FROM photo WHERE imagename = :name OR backupname = :name',
            ['name' => $name],
        );
    }

    /**
     * Alle Dateinamen, deren Fassung in diesem Filter oeffentlich liegen darf.
     *
     * @return array<string, true>
     */
    public function names(string $filter): array
    {
        $names = [];

        foreach ($this->connection->iterateColumn('SELECT p.imagename ' . self::conditions($filter), ['yes' => true, 'no' => false], self::TYPES) as $name) {
            $names[(string) $name] = true;
        }

        return $names;
    }

    private static function conditions(string $filter): string
    {
        return self::FROM . (Photo::BLURRED_FILTER === $filter ? '' : self::NOT_BLURRED);
    }
}
