<?php declare(strict_types=1);

namespace App\Criticalmass\OpenStreetMap\NominatimCityBridge;

/**
 * Nominatim wurde nicht gefragt oder hat nicht geantwortet (eigenes
 * Kontingent erschoepft, 429, Zeitueberschreitung, Wartung).
 *
 * Wird aus der Rueckruffunktion des Zwischenspeichers geworfen, damit ein
 * solches Scheitern nicht als "keine Stadt" gespeichert wird.
 */
final class NominatimUnavailableException extends \RuntimeException
{
}
