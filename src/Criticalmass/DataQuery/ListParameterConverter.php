<?php declare(strict_types=1);

namespace App\Criticalmass\DataQuery;

use App\Criticalmass\DataQuery\Query\VisibleCityRideQuery;
use App\Entity\City;
use App\Entity\Ride;
use App\Security\ApiToken\ApiGrant;
use MalteHuebner\DataQueryBundle\Exception\InvalidParameterValueException;
use MalteHuebner\DataQueryBundle\Parameter\SizeParameter;
use MalteHuebner\DataQueryBundle\RequestParameterList\RequestParameterList;
use MalteHuebner\DataQueryBundle\RequestParameterList\RequestToListConverter;
use Symfony\Component\HttpFoundation\Request;

/**
 * Wandelt die Query-Parameter der Listen-Endpunkte (API und MCP) um und begrenzt
 * dabei ihre Zahlenwerte.
 *
 * Eine groessere `size` wird auf die Obergrenze gesetzt, nicht verworfen: Das
 * Bundle ersetzt eine ungueltige `size` durch 10, und der Aufrufer bekaeme
 * unbemerkt eine viel zu kurze Liste.
 *
 * Die Obergrenzen liegen ueber dem, was die eigenen Dienste brauchen. Wer sie
 * senkt, prueft vorher: `activity` holt alle Staedte in einem Aufruf
 * (12/2026: 743), der ride-generator alle Touren einer Stadt
 * (hoechstens 331) und mit `extended` alle Touren eines Monats (274).
 */
final class ListParameterConverter
{
    /** Ohne geprueftes Token. */
    public const int MAX_SIZE = 500;
    public const int MAX_SIZE_CITY = 2000;
    public const int MAX_SIZE_RIDE = 1000;

    /** Mit API-Token samt freigegebenem Recht oder mit Dienst-Token (ApiGrant). */
    public const int MAX_SIZE_GRANTED = SizeParameter::DEFAULT_MAX_SIZE;
    public const int MAX_SIZE_GRANTED_RIDE_EXTENDED = 5000;

    /** Kleinster und groesster Wert je Parameter; ohne Eintrag zaehlt nur der Bereich von int. */
    private const array RANGES = [
        'page' => [null, 100_000],
        'from' => [null, 10_000_000],
        'year' => [null, 9999],
        'month' => [null, null],
        'day' => [null, null],
        'fromDateTime' => [-62_135_596_800, 253_402_300_799],
        'untilDateTime' => [-62_135_596_800, 253_402_300_799],
    ];

    private function __construct()
    {
    }

    /**
     * @param class-string $entityFqcn
     *
     * @throws InvalidParameterValueException antwortet mit 400
     */
    public static function convert(Request $request, string $entityFqcn): RequestParameterList
    {
        $parameterList = RequestToListConverter::convert($request);

        // Den Schalter setzt nur die Anwendung selbst, nach der Umwandlung.
        if ($parameterList->has(VisibleCityRideQuery::PARAMETER)) {
            $parameterList->add(VisibleCityRideQuery::PARAMETER, 'false');
        }

        foreach (self::RANGES as $name => [$min, $max]) {
            if ($parameterList->has($name)) {
                self::assertRange($name, $parameterList->get($name), $min, $max);
            }
        }

        if ($parameterList->has('size')) {
            $size = trim($parameterList->get('size'));

            if (preg_match('/^\d+$/', $size) && (self::toInt($size) ?? PHP_INT_MAX) > ($maxSize = self::maxSize($request, $entityFqcn))) {
                $parameterList->add('size', (string) $maxSize);
            } else {
                self::assertRange('size', $size, null, null);
            }
        }

        return $parameterList;
    }

    /** @param class-string $entityFqcn */
    private static function maxSize(Request $request, string $entityFqcn): int
    {
        $extended = Ride::class === $entityFqcn && $request->query->getBoolean('extended');

        if (ApiGrant::isGranted($request)) {
            return $extended ? self::MAX_SIZE_GRANTED_RIDE_EXTENDED : self::MAX_SIZE_GRANTED;
        }

        return match ($entityFqcn) {
            City::class => self::MAX_SIZE_CITY,
            Ride::class => $extended ? self::MAX_SIZE : self::MAX_SIZE_RIDE,
            default => self::MAX_SIZE,
        };
    }

    /**
     * Was keine Ganzzahl ist, lehnt das Bundle selbst mit 400 ab.
     */
    private static function assertRange(string $name, string $value, ?int $min, ?int $max): void
    {
        $value = trim($value);

        if (!preg_match('/^-?\d+$/', $value)) {
            return;
        }

        $number = self::toInt($value);

        if (null === $number || (null !== $min && $number < $min) || (null !== $max && $number > $max)) {
            throw new InvalidParameterValueException($name, $value, 'integer in the supported range');
        }
    }

    /**
     * null, wenn die Ziffernfolge nicht in einen int passt. filter_var() lehnt
     * fuehrende Nullen ab, der weather-fetcher schickt aber month=06.
     */
    private static function toInt(string $digits): ?int
    {
        $value = filter_var(preg_replace('/^(-?)0+(?=\d)/', '$1', $digits), FILTER_VALIDATE_INT);

        return false === $value ? null : $value;
    }
}
