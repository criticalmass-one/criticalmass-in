<?php declare(strict_types=1);

namespace Tests\Validator;

use App\Entity\City;
use App\Entity\FrontpageTeaser;
use App\Entity\Photo;
use App\Entity\Ride;
use App\Entity\User;
use App\Validator\Constraint\SafeImage;
use App\Validator\SafeImageValidator;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;
use Tests\Criticalmass\Image\Guard\ImageBombGuardTest;

/**
 * Fund G2: Assert\File prueft nur Dateigroesse und MIME-Typ. Ein PNG von ein
 * paar hundert Byte mit 100.000 × 100.000 Pixeln im Kopf kam durch jedes
 * Bildformular (Foto, Profilfoto, Stadt, Tour, Startseiten-Teaser).
 *
 * @extends ConstraintValidatorTestCase<SafeImageValidator>
 */
final class SafeImageValidatorTest extends ConstraintValidatorTestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function createValidator(): SafeImageValidator
    {
        return new SafeImageValidator();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    private function file(string $bytes): File
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'safeimage_');
        file_put_contents($path, $bytes);
        $this->files[] = $path;

        return new File($path);
    }

    public function testNullIsValid(): void
    {
        $this->validator->validate(null, new SafeImage());

        $this->assertNoViolation();
    }

    public function testAnOrdinaryImagePasses(): void
    {
        $this->validator->validate($this->file(ImageBombGuardTest::png(1200, 800)), new SafeImage());

        $this->assertNoViolation();
    }

    public function testAPixelFloodIsAViolation(): void
    {
        $this->validator->validate($this->file(ImageBombGuardTest::png(100_000, 100_000)), new SafeImage());

        self::assertCount(1, $this->context->getViolations());
        self::assertStringContainsString('zu groß', (string) $this->context->getViolations()->get(0)->getParameters()['{{ reason }}']);
    }

    public function testAManyFrameGifIsAViolation(): void
    {
        $this->validator->validate($this->file(ImageBombGuardTest::gif(500)), new SafeImage());

        self::assertCount(1, $this->context->getViolations());
    }

    public function testNonImagesAreLeftToAssertFile(): void
    {
        $this->validator->validate($this->file('<!DOCTYPE html><html><body>x</body></html>'), new SafeImage());

        $this->assertNoViolation();
    }

    /**
     * Jedes Bildfeld, das Vich hochlaedt, traegt die Bedingung.
     */
    public function testEveryUploadableImageFieldIsGuarded(): void
    {
        foreach ([Photo::class, User::class, City::class, Ride::class, FrontpageTeaser::class] as $class) {
            $attributes = (new \ReflectionProperty($class, 'imageFile'))->getAttributes(SafeImage::class);

            self::assertCount(1, $attributes, sprintf('%s::$imageFile prueft die Abmessungen nicht.', $class));
        }
    }
}
