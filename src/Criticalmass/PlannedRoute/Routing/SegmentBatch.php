<?php declare(strict_types=1);

namespace App\Criticalmass\PlannedRoute\Routing;

/**
 * Was der Editor in einem Aufruf rechnen lassen will: ein Profil, eine Streckenführung und
 * einige Abschnitte.
 */
final readonly class SegmentBatch
{
    /**
     * @param list<SegmentRequest> $segments
     */
    public function __construct(
        public string $profile,
        public array $segments,
        public RoutingPreference $preference = RoutingPreference::DEFAULT,
    ) {
    }
}
