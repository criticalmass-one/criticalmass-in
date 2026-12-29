<?php declare(strict_types=1);

namespace Tests\Form;

use App\Criticalmass\Image\PhotoPlacement\PhotoPositionList;
use App\Form\Type\PhotoPositionsType;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\Validator\Validation;

/**
 * Die Eingabepruefung des Formulars „Fotos verorten“: Die Karte im Browser
 * schreibt ein verstecktes Feld mit den geaenderten Positionen als JSON.
 */
class PhotoPositionsTypeTest extends TypeTestCase
{
    protected function getExtensions(): array
    {
        return [new ValidatorExtension(Validation::createValidator())];
    }

    /** @param array<string, mixed> $data */
    private function submit(array $data): FormInterface
    {
        $form = $this->factory->create(PhotoPositionsType::class);
        $form->submit($data);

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

    public function testTheOnlyFieldIsHidden(): void
    {
        $form = $this->factory->create(PhotoPositionsType::class);

        self::assertCount(1, $form);
        self::assertInstanceOf(HiddenType::class, $form->get('positions')->getConfig()->getType()->getInnerType());
        self::assertNull($form->getConfig()->getDataClass());
    }

    public function testAListOfPositionsIsAccepted(): void
    {
        $form = $this->submit(['positions' => '[{"id":12,"latitude":53.5611,"longitude":9.9895},{"id":13,"latitude":null,"longitude":null}]']);

        self::assertTrue($form->isSynchronized());
        self::assertTrue($form->isValid(), implode(' ', $this->messages($form)));
        self::assertSame([
            ['id' => 12, 'latitude' => 53.5611, 'longitude' => 9.9895],
            ['id' => 13, 'latitude' => null, 'longitude' => null],
        ], PhotoPositionsType::parse($form->getData()));
    }

    public function testWhatTheMapWritesIsAccepted(): void
    {
        // So schreibt JSON.stringify() die Liste: ganze Grade ohne Nachkommastelle.
        $form = $this->submit(['positions' => '[{"id":7,"latitude":54,"longitude":-10.000001}]']);

        self::assertTrue($form->isValid());
        self::assertSame([['id' => 7, 'latitude' => 54.0, 'longitude' => -10.000001]], PhotoPositionsType::parse($form->getData()));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidInput(): iterable
    {
        $entry = '{"id":%d,"latitude":53.5,"longitude":10.1}';

        yield 'Feld fehlt' => [[], PhotoPositionsType::MESSAGE_EMPTY];
        yield 'Feld leer' => [['positions' => ''], PhotoPositionsType::MESSAGE_EMPTY];
        yield 'kein JSON' => [['positions' => 'kaputt'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'abgeschnittenes JSON' => [['positions' => '[{"id":1,"latitude":53.5'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'leere Liste' => [['positions' => '[]'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'Objekt statt Liste' => [['positions' => '{"id":1,"latitude":53.5,"longitude":10.1}'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'Zahl' => [['positions' => '5'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'null' => [['positions' => 'null'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'zu tief verschachtelt' => [['positions' => '[{"id":1,"latitude":{"a":{"b":1}},"longitude":10.1}]'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'Breite zu gross' => [['positions' => '[{"id":1,"latitude":91,"longitude":10.1}]'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'Null-Insel' => [['positions' => '[{"id":1,"latitude":0,"longitude":0}]'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'id als Text' => [['positions' => '[{"id":"1","latitude":53.5,"longitude":10.1}]'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'id jenseits von 64 Bit' => [['positions' => '[{"id":99999999999999999999,"latitude":53.5,"longitude":10.1}]'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'id doppelt' => [['positions' => '[' . sprintf($entry, 1) . ',' . sprintf($entry, 1) . ']'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'zu viele Eintraege' => [
            ['positions' => '[' . implode(',', array_map(static fn (int $id): string => sprintf($entry, $id), range(1, PhotoPositionList::MAX_ENTRIES + 1))) . ']'],
            PhotoPositionsType::MESSAGE_INVALID,
        ];
        yield 'zu lang' => [['positions' => '[' . str_repeat(' ', 200000) . sprintf($entry, 1) . ']'], PhotoPositionsType::MESSAGE_INVALID];
        yield 'Liste statt Text' => [['positions' => ['[]']], PhotoPositionsType::MESSAGE_INVALID];
        yield 'zusaetzliches Feld' => [['positions' => '[' . sprintf($entry, 1) . ']', 'mehr' => 'x'], 'This form should not contain extra fields.'];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('invalidInput')]
    public function testInvalidInputIsRefusedWithOneMessage(array $data, string $message): void
    {
        $form = $this->submit($data);

        self::assertFalse($form->isSubmitted() && $form->isValid());
        self::assertSame([$message], $this->messages($form));
    }

    public function testTheLargestListFitsIntoTheField(): void
    {
        $entries = array_map(
            static fn (int $id): string => sprintf('{"id":%d,"latitude":-53.123456,"longitude":-179.123456}', 1000000 + $id),
            range(1, PhotoPositionList::MAX_ENTRIES),
        );
        $form = $this->submit(['positions' => '[' . implode(',', $entries) . ']']);

        self::assertTrue($form->isValid(), implode(' ', $this->messages($form)));
        self::assertCount(PhotoPositionList::MAX_ENTRIES, PhotoPositionsType::parse($form->getData()) ?? []);
    }

    public function testParseRefusesAnythingButFormData(): void
    {
        self::assertNull(PhotoPositionsType::parse(null));
        self::assertNull(PhotoPositionsType::parse('[]'));
        self::assertNull(PhotoPositionsType::parse(['positions' => null]));
        self::assertNull(PhotoPositionsType::parse(['positions' => ['x']]));
    }
}
