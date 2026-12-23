<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

/**
 * Der Routing-Dienst ist nicht eingerichtet oder nicht zu erreichen. Die Meldung darf
 * weder Adresse noch Koordinaten enthalten — sie kann im Log landen.
 */
class SegmentRoutingException extends \RuntimeException
{
}
