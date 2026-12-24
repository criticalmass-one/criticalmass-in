<?php declare(strict_types=1);

namespace Tests\Entity;

use App\Criticalmass\TextParser\TextLength;
use App\Entity\City;
use App\Entity\Location;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\Subride;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

class TextLengthTest extends TestCase
{
    /** @return iterable<string, array{class-string, string, int}> */
    public static function limitedTexts(): iterable
    {
        yield 'post' => [Post::class, 'text', TextLength::POST];
        yield 'city description' => [City::class, 'description', TextLength::DESCRIPTION];
        yield 'city long description' => [City::class, 'longDescription', TextLength::DESCRIPTION];
        yield 'ride description' => [Ride::class, 'description', TextLength::DESCRIPTION];
        yield 'ride social description' => [Ride::class, 'socialDescription', TextLength::DESCRIPTION];
        yield 'ride disabled message' => [Ride::class, 'disabledReasonMessage', TextLength::DESCRIPTION];
        yield 'subride description' => [Subride::class, 'description', TextLength::DESCRIPTION];
        yield 'location description' => [Location::class, 'description', TextLength::DESCRIPTION];
        yield 'photo description' => [Photo::class, 'description', TextLength::DESCRIPTION];
    }

    /** @param class-string $class */
    #[DataProvider('limitedTexts')]
    public function testTextsAreLimited(string $class, string $property, int $limit): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        // Umlaute zaehlen als ein Zeichen.
        self::assertCount(0, $validator->validatePropertyValue($class, $property, str_repeat('ü', $limit)));
        self::assertCount(1, $validator->validatePropertyValue($class, $property, str_repeat('ü', $limit + 1)));

        // Ein Zeilenumbruch zaehlt ebenfalls als ein Zeichen, auch als CRLF.
        self::assertCount(0, $validator->validatePropertyValue($class, $property, str_repeat("a\r\n", intdiv($limit, 2))));
        self::assertCount(1, $validator->validatePropertyValue($class, $property, str_repeat("a\r\n", intdiv($limit, 2)) . 'a'));
    }

    public function testPhotosOfDisabledCitiesAreClosedForPosts(): void
    {
        $city = (new City())->setEnabled(true);
        $ride = (new Ride())->setCity($city)->setEnabled(false);
        $photo = (new Photo())->setRide($ride)->setEnabled(true);
        $photoWithoutRide = (new Photo())->setCity($city)->setEnabled(true);

        self::assertTrue($photo->isOpenForPosts(), 'Fotos abgesagter Touren bleiben kommentierbar');
        self::assertTrue($photoWithoutRide->isOpenForPosts());

        $city->setEnabled(false);
        self::assertFalse($photo->isOpenForPosts());
        self::assertFalse($photoWithoutRide->isOpenForPosts());

        $city->setEnabled(true);
        $photo->setEnabled(false);
        self::assertFalse($photo->isOpenForPosts());
    }

    public function testCancelledRidesAndRidesOfDisabledCitiesAreClosedForPosts(): void
    {
        $city = (new City())->setEnabled(true);
        $ride = (new Ride())->setCity($city)->setEnabled(true);

        self::assertTrue($ride->isOpenForPosts());

        $ride->setEnabled(false);
        self::assertFalse($ride->isOpenForPosts());

        $ride->setEnabled(true);
        $city->setEnabled(false);
        self::assertFalse($ride->isOpenForPosts());
    }
}
