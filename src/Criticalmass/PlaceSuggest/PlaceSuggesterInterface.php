<?php declare(strict_types=1);

namespace App\Criticalmass\PlaceSuggest;

interface PlaceSuggesterInterface
{
    /** So viele Vorschläge gibt es höchstens. */
    public const int MAX_PLACES = 5;

    /**
     * Ob ein Dienst eingerichtet ist. Ohne ihn bietet die Oberfläche keine Vorschläge an.
     */
    public function isAvailable(): bool;

    /**
     * Vorschläge zu einem angefangenen Ortsnamen, die besten zuerst. Eine leere Liste heißt:
     * Der Dienst kennt nichts Passendes.
     *
     * @return list<PlaceSuggestion>
     *
     * @throws PlaceSuggestException ohne Dienst oder wenn er nicht brauchbar antwortet
     */
    public function suggest(PlaceQuery $query): array;
}
