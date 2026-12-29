<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

/**
 * Rechnet Abschnitte einer Route entlang von Wegen.
 */
interface SegmentRouterInterface
{
    /**
     * Ob überhaupt ein Dienst eingerichtet ist. Ohne ihn zeichnet der Editor gerade Linien.
     */
    public function isAvailable(): bool;

    /**
     * Ein Ergebnis je Abschnitt, in derselben Reihenfolge; null, wo der Dienst keinen Weg
     * gefunden hat, `RoutedSegment::unanswered()`, wo er nur für diesen Abschnitt
     * ausgefallen ist, und `RoutedSegment::timedOut()`, wo er die Rechnung nach seiner
     * eigenen Frist abgebrochen hat (der Dienst gilt dabei als erreichbar). `$preference` ist die Streckenführung; als Enum, damit kein Text aus
     * einer Anfrage bis zum Dienst reicht.
     *
     * @param list<SegmentRequest> $segments
     *
     * @return list<RoutedSegment|null>
     *
     * @throws SegmentRoutingException wenn der Dienst als Ganzes ausfällt
     */
    public function route(string $profile, array $segments, RoutingPreference $preference = RoutingPreference::DEFAULT): array;
}
