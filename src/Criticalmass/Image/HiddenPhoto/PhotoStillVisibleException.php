<?php declare(strict_types=1);

namespace App\Criticalmass\Image\HiddenPhoto;

/** Dateien sichtbarer Fotos werden nie geloescht. */
final class PhotoStillVisibleException extends \LogicException
{
}
