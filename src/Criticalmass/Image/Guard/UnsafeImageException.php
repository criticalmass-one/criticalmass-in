<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Guard;

/**
 * Ein Bild, das die App nicht verarbeiten will: kein unterstuetztes Rasterformat,
 * zu gross oder zu viele Einzelbilder. Die Meldung ist fuer Nutzer gedacht.
 */
final class UnsafeImageException extends \RuntimeException
{
}
