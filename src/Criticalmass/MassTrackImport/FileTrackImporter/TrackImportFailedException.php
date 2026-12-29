<?php declare(strict_types=1);

namespace App\Criticalmass\MassTrackImport\FileTrackImporter;

use Doctrine\DBAL\Exception\DriverException;

/** Der Import ist gescheitert und vollständig zurückgerollt; er lässt sich wiederholen. */
final class TrackImportFailedException extends \RuntimeException
{
    public static function from(\Throwable $cause): self
    {
        // PostgreSQL nennt in der Meldung ganze Zeilen, also auch Koordinaten. Die Ausnahme
        // landet im Log, deshalb bleiben davon nur Klasse und Fehlercode.
        if ($cause instanceof DriverException) {
            return new self(sprintf('The track import failed: %s (SQLSTATE %s).', $cause::class, $cause->getSQLState() ?? 'unknown'));
        }

        return new self(sprintf('The track import failed: %s', $cause->getMessage()), 0, $cause);
    }
}
