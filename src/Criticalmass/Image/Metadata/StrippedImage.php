<?php declare(strict_types=1);

namespace App\Criticalmass\Image\Metadata;

final readonly class StrippedImage
{
    public function __construct(
        public string $content,
        /** Standen in den entfernten Metadaten Angaben zum Aufnahmeort? */
        public bool $hadLocation,
    ) {
    }
}
