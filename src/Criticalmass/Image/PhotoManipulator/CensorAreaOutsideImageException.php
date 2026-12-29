<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator;

/**
 * Keine der uebergebenen Flaechen liegt im Bild — es gaebe nichts zu aendern.
 */
final class CensorAreaOutsideImageException extends \InvalidArgumentException
{
}
