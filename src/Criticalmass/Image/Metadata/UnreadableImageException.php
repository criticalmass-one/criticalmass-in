<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Metadata;

/**
 * Die Datei ist beschaedigt, abgeschnitten oder kein JPEG, PNG, GIF oder WebP.
 * Die Meldung nennt nur den Grund, nie Inhalte aus der Datei.
 */
final class UnreadableImageException extends \RuntimeException
{
}
