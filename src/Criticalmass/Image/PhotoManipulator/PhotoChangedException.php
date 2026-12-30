<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Das Foto wurde waehrend der Bearbeitung geloescht oder sein Bild ersetzt. Endet als 409. */
final class PhotoChangedException extends ConflictHttpException
{
    public function __construct()
    {
        parent::__construct('Das Foto wurde inzwischen geändert.');
    }
}
