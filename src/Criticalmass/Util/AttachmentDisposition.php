<?php declare(strict_types=1);

namespace App\Criticalmass\Util;

use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Content-Disposition fuer einen Download, dessen Dateiname aus einem frei
 * eingegebenen Text entsteht. Die Endung ist immer die angegebene.
 */
final class AttachmentDisposition
{
    private function __construct()
    {
    }

    public static function create(string $name, string $extension): string
    {
        // Schraegstriche und Prozentzeichen lehnt HeaderUtils ab.
        $name = str_replace(['/', '\\', '%'], '-', mb_scrub($name, 'UTF-8'));
        $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $name));
        $filename = sprintf('%s.%s', '' !== $name ? $name : 'download', $extension);
        $fallback = (string) preg_replace('/[^\x20-\x7e]|"/u', '_', $filename);

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $fallback);
    }
}
