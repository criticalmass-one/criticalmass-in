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
     * gefunden hat.
     *
     * @param list<SegmentRequest> $segments
     *
     * @return list<RoutedSegment|null>
     *
     * @throws SegmentRoutingException wenn der Dienst als Ganzes ausfällt
     */
    public function route(string $profile, array $segments): array;
}
