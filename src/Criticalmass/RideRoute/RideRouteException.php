<?php declare(strict_types=1);

namespace App\Criticalmass\RideRoute;

/**
 * Ein Routenverlauf, der so nicht an die Tour kommt. Die Meldung ist für das Formular
 * gedacht und nennt weder Inhalte einer Datei noch den Namen einer Route.
 */
final class RideRouteException extends \RuntimeException
{
}
