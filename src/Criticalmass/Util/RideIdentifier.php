<?php declare(strict_types=1);

namespace App\Criticalmass\Util;

/**
 * Der Teil einer Touradresse nach der Stadt: ein Datum oder ein Slug.
 */
final class RideIdentifier
{
    /**
     * Das Datum in der Adresse, null bei einem Slug. Relative Angaben und Monatsnamen,
     * die DateTime ebenfalls versteht, sind Slugs.
     */
    public static function date(string $identifier): ?\DateTime
    {
        if (1 !== preg_match('/^\d{4}-\d{2}/', $identifier)) {
            return null;
        }

        try {
            return new \DateTime($identifier);
        } catch (\Exception) {
            return null;
        }
    }
}
