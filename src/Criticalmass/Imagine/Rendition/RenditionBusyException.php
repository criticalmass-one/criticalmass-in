<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\Rendition;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Alle Rechenplaetze fuer Bildfassungen sind belegt, oder dieselbe Fassung
 * wird schon zu lange von einer anderen Anfrage berechnet. Endet als 503 mit
 * Retry-After; Liips Controller faengt diese Ausnahme nicht ab.
 */
final class RenditionBusyException extends ServiceUnavailableHttpException
{
    public function __construct(string $message, int $retryAfter = 10)
    {
        parent::__construct($retryAfter, $message);
    }
}
