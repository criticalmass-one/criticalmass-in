<?php declare(strict_types=1);

namespace App\Criticalmass\Activity;

/**
 * Was die Quelle über eine Datei hinaus weiß, etwa die Zeile aus Stravas activities.csv.
 */
final readonly class ActivityMetadata
{
    public function __construct(
        public string $source,
        public ?string $externalId = null,
        public ?string $title = null,
        public ?string $sport = null,
        public string $timezone = 'Europe/Berlin',
        public ?TimeWindow $window = null,
        public RecordedNumbers $numbers = new RecordedNumbers(),
    ) {
    }
}
