<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute;

/**
 * Was der Editor abgeschickt hat, ergibt keine Route. Die Meldung ist für den Nutzer
 * gedacht und nennt nie Inhalte der Route.
 */
class PlannedRouteEditException extends \RuntimeException
{
}
