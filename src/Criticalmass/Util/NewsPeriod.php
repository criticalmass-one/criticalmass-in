<?php declare(strict_types=1);

namespace App\Criticalmass\Util;

/**
 * Neuigkeiten zeigen nur, was hoechstens ein Jahr alt ist. Aeltere Beitraege
 * bleiben gespeichert und ueber ihre eigenen Seiten erreichbar.
 */
final class NewsPeriod
{
    public const int MAX_AGE_DAYS = 365;

    private function __construct()
    {
    }

    public static function start(): \DateTime
    {
        return new \DateTime(sprintf('@%d', time() - self::MAX_AGE_DAYS * 86400));
    }
}
