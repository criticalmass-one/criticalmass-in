<?php declare(strict_types=1);

namespace App\Criticalmass\Geo\TrackFile;

/**
 * Die Datei ist lesbar, enthält aber keine Lage — etwa eine Fahrt auf der Rolle.
 */
final class NoGpsPointsException extends \RuntimeException
{
}
