<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/** Eine andere Anfrage bearbeitet dieses Foto seit Laengerem. Endet als 503 mit Retry-After. */
final class PhotoBusyException extends ServiceUnavailableHttpException
{
    public function __construct(int $retryAfter = 10)
    {
        parent::__construct($retryAfter, 'Das Foto wird gerade bearbeitet.');
    }
}
