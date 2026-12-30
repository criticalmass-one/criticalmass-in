<?php declare(strict_types=1);

namespace Tests\Entity;

use App\Entity\Ride;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

/** Datum, Strecke und Dauer einer Tour liegen in einem festen Rahmen. */
class RideFrameTest extends TestCase
{
    /** @return iterable<string, array{string, mixed, bool}> */
    public static function values(): iterable
    {
        yield 'usual duration' => ['estimatedDuration', 2.5, true];
        yield 'zero duration' => ['estimatedDuration', 0.0, true];
        yield 'negative duration' => ['estimatedDuration', -1.0, false];
        yield 'endless duration' => ['estimatedDuration', \INF, false];
        yield 'long ride' => ['estimatedDistance', 600.0, true];
        yield 'negative distance' => ['estimatedDistance', -1.0, false];
        yield 'endless distance' => ['estimatedDistance', \INF, false];
        yield 'early ride' => ['dateTime', new \DateTime('1992-09-25 18:00'), true];
        yield 'planned ride' => ['dateTime', new \DateTime('+2 years'), true];
        yield 'year one' => ['dateTime', new \DateTime('0001-01-01'), false];
        yield 'year 9999' => ['dateTime', new \DateTime('9999-01-01'), false];
    }

    #[DataProvider('values')]
    public function testFrame(string $property, mixed $value, bool $valid): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        self::assertSame($valid, 0 === \count($validator->validatePropertyValue(Ride::class, $property, $value, ['Default', Ride::ESTIMATE_VALIDATION_GROUP])));
    }

    /** Formulare ohne diese Felder pruefen nur die Standardgruppe. */
    public function testStoredEstimatesDoNotBlockTheForms(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        self::assertCount(0, $validator->validatePropertyValue(Ride::class, 'estimatedDuration', -1.0));
        self::assertCount(0, $validator->validatePropertyValue(Ride::class, 'estimatedDistance', 5000.0));
    }

    public function testDurationIntervalToleratesStoredValues(): void
    {
        $format = static fn (float $duration): string => (new Ride())->setEstimatedDuration($duration)->getDurationInterval()->format('%h:%i');

        self::assertSame('2:30', $format(2.5));
        self::assertSame('0:0', (new Ride())->getDurationInterval()->format('%h:%i'));
        self::assertSame('0:0', $format(-6.5));
        self::assertSame('0:0', $format(\INF));
        self::assertSame('0:0', $format(\NAN));
        self::assertSame('0:0', $format(1e12));
    }
}
