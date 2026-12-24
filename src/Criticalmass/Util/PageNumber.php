<?php declare(strict_types=1);

namespace App\Criticalmass\Util;

use Symfony\Component\HttpFoundation\Request;

/**
 * Seitenzahl aus der Adresse fuer den Paginator.
 *
 * Der KnpPaginator wirft bei Werten unter 1, und bei sehr grossen laeuft der
 * Offset aus dem Bereich von int. Beides waere ein 500er.
 */
final class PageNumber
{
    public const int MAX = 100_000;

    private function __construct()
    {
    }

    public static function fromRequest(Request $request): int
    {
        return min(self::MAX, max(1, $request->query->getInt('page', 1)));
    }
}
