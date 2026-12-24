<?php declare(strict_types=1);

namespace App\Criticalmass\Activity\Power;

/**
 * Bestleistung über eine Dauer und die Aktivität, aus der sie stammt.
 */
final readonly class PowerRecord
{
    public function __construct(
        public int $seconds,
        public int $watts,
        public int $activityId,
        public string $title,
        public \DateTimeInterface $startedAt,
        public string $timezone,
    ) {
    }
}
