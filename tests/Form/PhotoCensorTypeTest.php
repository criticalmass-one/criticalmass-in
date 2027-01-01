<?php declare(strict_types=1);

namespace Tests\Form;

use App\Form\Type\PhotoCensorType;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\Validator\Validation;

/**
 * Die Eingabepruefung des Formulars „Foto zensieren“: Was der Editor im Browser
 * in die versteckten Felder schreibt, wird nur als Liste brauchbarer Flaechen
 * angenommen.
 */
class PhotoCensorTypeTest extends TypeTestCase
{
    private const array AREA = ['x' => 10, 'y' => 20, 'width' => 300, 'height' => 150];

    protected function getExtensions(): array
    {
        return [new ValidatorExtension(Validation::createValidator())];
    }

    /** @param array<string, mixed> $data */
    private function submit(array $data): FormInterface
    {
        $form = $this->factory->create(PhotoCensorType::class);
        $form->submit($data + ['height' => '1200']);

        return $form;
    }

    /** @return list<string> */
    private function messages(FormInterface $form): array
    {
        $messages = [];

        foreach ($form->getErrors(true) as $error) {
            $messages[] = $error->getMessage();
        }

        return $messages;
    }

    public function testValidAreasAreAccepted(): void
    {
        $form = $this->submit(['areas' => json_encode([self::AREA, ['x' => 0.5, 'y' => 0, 'width' => 1.25, 'height' => 2]]), 'width' => '1600']);

        self::assertTrue($form->isSynchronized());
        self::assertTrue($form->isValid(), implode(' | ', $this->messages($form)));

        $parsed = PhotoCensorType::parse($form->getData());

        self::assertNotNull($parsed);
        self::assertSame(1600, $parsed['width']);
        self::assertSame(1200, $parsed['height']);
        self::assertSame([
            ['x' => 10.0, 'y' => 20.0, 'width' => 300.0, 'height' => 150.0],
            ['x' => 0.5, 'y' => 0.0, 'width' => 1.25, 'height' => 2.0],
        ], $parsed['areas']);
    }

    public function testTheLimitsOfTheAreaListApply(): void
    {
        self::assertTrue($this->submit(['areas' => json_encode(array_fill(0, 50, self::AREA)), 'width' => '10000'])->isValid());
        self::assertFalse($this->submit(['areas' => json_encode(array_fill(0, 51, self::AREA)), 'width' => '10000'])->isValid());
        self::assertFalse($this->submit(['areas' => json_encode([self::AREA]), 'width' => '10001'])->isValid());
        self::assertTrue($this->submit(['areas' => json_encode([self::AREA]), 'width' => '11'])->isValid());
        // x liegt nicht mehr im Bild.
        self::assertFalse($this->submit(['areas' => json_encode([self::AREA]), 'width' => '10'])->isValid());
    }

    public function testTheHeightIsRequired(): void
    {
        foreach ([null, '', '0', '-5', '1e3', '100000', '600.5'] as $height) {
            $form = $this->submit(['areas' => json_encode([self::AREA]), 'width' => '1600', 'height' => $height]);

            self::assertFalse($form->isValid());
            self::assertSame([PhotoCensorType::MESSAGE_INVALID], array_values(array_unique($this->messages($form))));
            self::assertNull(PhotoCensorType::parse($form->getData()));
        }
    }

    public function testNoAreaAtAllHasItsOwnMessage(): void
    {
        $form = $this->submit(['areas' => '', 'width' => '1600']);

        self::assertFalse($form->isValid());
        self::assertSame([PhotoCensorType::MESSAGE_EMPTY], $this->messages($form));
    }

    /** @return iterable<string, array{mixed, mixed}> */
    public static function invalid(): iterable
    {
        $area = json_encode([self::AREA]);

        yield 'kein JSON' => ['{kaputt', '1600'];
        yield 'leere Liste' => ['[]', '1600'];
        yield 'Objekt statt Liste' => ['{"a":{"x":1,"y":1,"width":1,"height":1}}', '1600'];
        yield 'Zahl' => ['5', '1600'];
        yield 'null' => ['null', '1600'];
        yield 'Zeichenkette' => ['"x"', '1600'];
        yield 'Wert als Text' => ['[{"x":"1","y":1,"width":1,"height":1}]', '1600'];
        yield 'Schluessel fehlt' => ['[{"x":1,"y":1,"width":1}]', '1600'];
        yield 'negativ' => ['[{"x":1,"y":-1,"width":1,"height":1}]', '1600'];
        yield 'ohne Hoehe' => ['[{"x":1,"y":1,"width":1,"height":0}]', '1600'];
        yield 'riesig' => ['[{"x":1,"y":1,"width":1e9,"height":1}]', '1600'];
        yield 'zu tief' => ['[{"x":{"a":{"b":1}},"y":1,"width":1,"height":1}]', '1600'];
        yield 'ueberlang' => ['[' . str_repeat(' ', 8000) . ']', '1600'];
        yield 'Breite leer' => [$area, ''];
        yield 'Breite 0' => [$area, '0'];
        yield 'Breite mit Vorzeichen' => [$area, '+800'];
        yield 'Breite mit Leerzeichen' => [$area, '8 00'];
        yield 'Breite gebrochen' => [$area, '800.0'];
        yield 'Breite in Exponentialschreibweise' => [$area, '1e3'];
        yield 'Breite sechsstellig' => [$area, '100000'];
        yield 'Breite fehlt' => [$area, null];
    }

    #[DataProvider('invalid')]
    public function testInvalidInputIsRefused(mixed $areas, mixed $width): void
    {
        $form = $this->submit(['areas' => $areas, 'width' => $width]);

        self::assertFalse($form->isValid());
        self::assertNotSame([], $this->messages($form));
        self::assertNull(PhotoCensorType::parse($form->getData()));
    }

    public function testParseRefusesAnythingThatIsNotFormData(): void
    {
        self::assertNull(PhotoCensorType::parse(null));
        self::assertNull(PhotoCensorType::parse('x'));
        self::assertNull(PhotoCensorType::parse([]));
        self::assertNull(PhotoCensorType::parse(['areas' => [self::AREA], 'width' => '1600', 'height' => '1200']));
        self::assertNull(PhotoCensorType::parse(['areas' => json_encode([self::AREA]), 'width' => 1600, 'height' => '1200']));
    }
}
