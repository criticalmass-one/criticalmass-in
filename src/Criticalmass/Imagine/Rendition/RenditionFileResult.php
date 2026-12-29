<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\Rendition;

final readonly class RenditionFileResult
{
    public function __construct(
        public RenditionFileStatus $status,
        public bool $hadLocation = false,
        public int $savedBytes = 0,
        /** Grund eines Fehlschlags, ohne Inhalte aus der Datei. */
        public string $reason = '',
    ) {
    }
}
