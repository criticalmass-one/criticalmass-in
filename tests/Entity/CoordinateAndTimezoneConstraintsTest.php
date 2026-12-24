<?php declare(strict_types=1);

namespace Tests\Entity;

use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Location;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\Subride;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class CoordinateAndTimezoneConstraintsTest extends TestCase
{
    /** @return iterable<string, array{class-string}> */
    public static function entityProvider(): iterable
    {
        foreach ([City::class, CityCycle::class, Location::class, Photo::class, Post::class, Ride::class, RideEstimate::class, Subride::class] as $fqcn) {
            yield $fqcn => [$fqcn];
        }
    }

    /** @param class-string $fqcn */
    #[DataProvider('entityProvider')]
    public function testCoordinatesAreLimitedToTheirRange(string $fqcn): void
    {
        foreach (['latitude' => 90.0, 'longitude' => 180.0] as $property => $limit) {
            foreach ([null, $limit, -$limit, 9.99] as $valid) {
                self::assertSame(0, $this->countViolations($fqcn, $property, $valid));
            }

            foreach ([$limit + 0.1, -$limit - 0.1, INF, -INF] as $invalid) {
                self::assertSame(1, $this->countViolations($fqcn, $property, $invalid));
            }
        }
    }

    #[DataProvider('timezoneProvider')]
    public function testCityTimezoneHasToBeKnown(string $timezone, bool $valid): void
    {
        self::assertSame($valid, 0 === $this->countViolations(City::class, 'timezone', $timezone));

        if ($valid) {
            self::assertSame($timezone, (new \DateTimeZone($timezone))->getName());
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function timezoneProvider(): iterable
    {
        yield 'usual' => ['Europe/Berlin', true];
        yield 'UTC' => ['UTC', true];
        yield 'older name' => ['Asia/Calcutta', true];
        yield 'typo' => ['America/Los_Angles', false];
        yield 'empty' => ['', false];
    }

    /** @param class-string $fqcn */
    private function countViolations(string $fqcn, string $property, mixed $value): int
    {
        return Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator()
            ->validatePropertyValue($fqcn, $property, $value)
            ->count();
    }
}
