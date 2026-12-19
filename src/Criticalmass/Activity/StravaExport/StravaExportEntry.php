<?php declare(strict_types=1);

namespace App\Criticalmass\Activity\StravaExport;

final readonly class StravaExportEntry
{
    public function __construct(
        public string $activityId,
        public ?string $title,
        public ?string $sport,
        /** Pfad der Datei, falls die Aktivität eine hat und sie im Export liegt */
        public ?string $filePath,
    ) {
    }
}
