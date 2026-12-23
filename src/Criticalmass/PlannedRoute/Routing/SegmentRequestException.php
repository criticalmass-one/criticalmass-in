<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

/**
 * Die Anfrage an den Abschnitts-Endpunkt ist unbrauchbar. Ohne Meldung: Sie könnte nur
 * wiederholen, was abgeschickt wurde, und das sind Koordinaten.
 */
class SegmentRequestException extends \InvalidArgumentException
{
}
