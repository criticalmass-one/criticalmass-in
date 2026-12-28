<?php declare(strict_types=1);

namespace App\Criticalmass\PlaceSuggest;

/**
 * Der Dienst für Ortsvorschläge ist nicht eingerichtet oder hat nicht brauchbar
 * geantwortet. Die Ausnahme trägt weder Meldung noch Vorgänger: Beides nennte die Adresse
 * der Anfrage und damit den Suchbegriff.
 */
class PlaceSuggestException extends \RuntimeException
{
}
