<?php declare(strict_types=1);

namespace App\Criticalmass\Activity\StravaExport;

use App\Criticalmass\Activity\RecordedNumbers;
use App\Criticalmass\Activity\TimeWindow;

final readonly class StravaExportEntry
{
    public function __construct(
        public string $activityId,
        public ?string $title,
        public ?string $sport,
        /** Pfad der Datei, falls die Aktivität eine hat und sie im Export liegt */
        public ?string $filePath,
        /** null, wenn Beginn oder Dauer nicht zu lesen sind */
        public ?TimeWindow $window = null,
        public RecordedNumbers $numbers = new RecordedNumbers(),
    ) {
    }
}
