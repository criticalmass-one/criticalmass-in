<?php declare(strict_types=1);

namespace App\Criticalmass\Visibility;

/**
 * Fuer Aktionen, die ContentVisibilityListener nicht oder nur teilweise pruefen
 * soll, weil sie selbst mit einer gesperrten oder abgeschalteten Stadt umgehen.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class HandlesClosedPlace
{
    /**
     * @param bool $onlyBlocked true: Die Aktion zeigt den Hinweis einer gesperrten Stadt,
     *                          Abgeschaltetes weist weiter der Listener ab.
     *                          false: Die Aktion ruft ContentVisibility selbst auf.
     */
    public function __construct(
        public bool $onlyBlocked = false,
    ) {
    }
}
