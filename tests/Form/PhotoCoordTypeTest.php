<?php declare(strict_types=1);

namespace Tests\Form;

use App\Entity\Photo;
use App\Form\Type\PhotoCoordType;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\Validator\Validation;

/**
 * Die Eingabepruefung des Formulars „Foto verorten“: Die Karte im Browser
 * schreibt zwei versteckte Felder; angenommen wird nur ein Ort auf der Erde
 * oder gar keiner.
 */
class PhotoCoordTypeTest extends TypeTestCase
{
    protected function getExtensions(): array
    {
        return [new ValidatorExtension(Validation::createValidator())];
    }

    /** @param array<string, mixed> $data */
    private function submit(array $data): FormInterface
    {
        $form = $this->factory->create(PhotoCoordType::class, ['latitude' => '53.5611', 'longitude' => '9.9895']);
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

    public function testBothFieldsAreHidden(): void
    {
        $form = $this->factory->create(PhotoCoordType::class);

        self::assertCount(2, $form);
        self::assertInstanceOf(HiddenType::class, $form->get('latitude')->getConfig()->getType()->getInnerType());
        self::assertInstanceOf(HiddenType::class, $form->get('longitude')->getConfig()->getType()->getInnerType());
        // Ohne data_class: Ein abgelehnter Stand landet nie im Foto.
        self::assertNull($form->getConfig()->getDataClass());
    }

    /** @return iterable<string, array{string, string, float, float}> */
    public static function validPositions(): iterable
    {
        yield 'Hamburg' => ['53.5611', '9.9895', 53.5611, 9.9895];
        yield 'sechs Stellen, wie die Karte sie schreibt' => ['53.561100', '9.989500', 53.5611, 9.9895];
        yield 'Suedhalbkugel, westliche Laenge' => ['-33.86882', '-70.648270', -33.86882, -70.64827];
        yield 'ganze Zahlen' => ['48', '11', 48.0, 11.0];
        yield 'Nordpol, Datumsgrenze' => ['90', '180', 90.0, 180.0];
        yield 'Suedpol, Datumsgrenze' => ['-90.000000', '-180.000000', -90.0, -180.0];
        yield 'knapp neben dem Nullmeridian' => ['51.4779', '0.000001', 51.4779, 0.000001];
        yield 'knapp neben dem Aequator' => ['-0.000001', '36.8', -0.000001, 36.8];
        yield 'fuenfzehn Nachkommastellen' => ['53.123456789012345', '9.9', 53.123456789012345, 9.9];
    }

    #[DataProvider('validPositions')]
    public function testValidPositionsAreAccepted(string $latitude, string $longitude, float $expectedLatitude, float $expectedLongitude): void
    {
        $form = $this->submit(['latitude' => $latitude, 'longitude' => $longitude]);

        self::assertTrue($form->isSynchronized());
        self::assertTrue($form->isValid(), implode(' | ', $this->messages($form)));
        self::assertSame(['latitude' => $expectedLatitude, 'longitude' => $expectedLongitude], PhotoCoordType::parse($form->getData()));
    }

    public function testTwoEmptyFieldsMeanNoPosition(): void
    {
        $form = $this->submit(['latitude' => '', 'longitude' => '']);

        self::assertTrue($form->isValid(), implode(' | ', $this->messages($form)));
        self::assertSame(['latitude' => null, 'longitude' => null], PhotoCoordType::parse($form->getData()));
    }

    public function testNothingSubmittedMeansNoPosition(): void
    {
        $form = $this->submit([]);

        self::assertTrue($form->isValid(), implode(' | ', $this->messages($form)));
        self::assertSame(['latitude' => null, 'longitude' => null], PhotoCoordType::parse($form->getData()));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidInput(): iterable
    {
        yield 'Text' => [['latitude' => 'abc', 'longitude' => '9.99']];
        yield 'Breite 90.000001' => [['latitude' => '90.000001', 'longitude' => '9.99']];
        yield 'Breite -91' => [['latitude' => '-91', 'longitude' => '9.99']];
        yield 'Laenge 180.000001' => [['latitude' => '53.5', 'longitude' => '180.000001']];
        yield 'Laenge -999' => [['latitude' => '53.5', 'longitude' => '-999']];
        yield 'vierstellig' => [['latitude' => '53.5', 'longitude' => '1000']];
        yield 'nur Breite' => [['latitude' => '53.5', 'longitude' => '']];
        yield 'nur Laenge' => [['latitude' => '', 'longitude' => '9.99']];
        yield 'nur Breite abgeschickt' => [['latitude' => '53.5']];
        yield 'Null-Insel' => [['latitude' => '0', 'longitude' => '0']];
        yield 'Breite 0' => [['latitude' => '0.0', 'longitude' => '9.99']];
        yield 'Laenge 0' => [['latitude' => '53.5', 'longitude' => '0']];
        yield 'Laenge -0' => [['latitude' => '53.5', 'longitude' => '-0']];
        yield 'Exponent' => [['latitude' => '5e1', 'longitude' => '9.99']];
        yield 'Komma' => [['latitude' => '53,5', 'longitude' => '9.99']];
        yield 'hexadezimal' => [['latitude' => '0x35', 'longitude' => '9.99']];
        yield 'fuehrende Null' => [['latitude' => '053.5', 'longitude' => '9.99']];
        yield 'Punkt ohne Stellen' => [['latitude' => '53.', 'longitude' => '9.99']];
        yield 'Punkt ohne Vorkommastelle' => [['latitude' => '.5', 'longitude' => '9.99']];
        yield 'Pluszeichen' => [['latitude' => '+53.5', 'longitude' => '9.99']];
        yield 'Leerraum davor' => [['latitude' => ' 53.5', 'longitude' => '9.99']];
        yield 'Leerraum dahinter' => [['latitude' => '53.5 ', 'longitude' => '9.99']];
        yield 'Zeilenende' => [['latitude' => "53.5\n", 'longitude' => '9.99']];
        yield 'Nullbyte' => [['latitude' => "53.5\0", 'longitude' => '9.99']];
        yield 'NaN' => [['latitude' => 'NAN', 'longitude' => '9.99']];
        yield 'unendlich' => [['latitude' => '-INF', 'longitude' => '9.99']];
        yield 'sechzehn Nachkommastellen' => [['latitude' => '53.1234567890123456', 'longitude' => '9.99']];
        yield 'Liste' => [['latitude' => ['53.5'], 'longitude' => '9.99']];
        yield 'zusaetzliches Feld' => [['latitude' => '53.5', 'longitude' => '9.99', 'altitude' => '12']];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('invalidInput')]
    public function testInvalidInputIsRefused(array $data): void
    {
        $form = $this->submit($data);

        self::assertFalse($form->isValid());
        self::assertNotSame([], $this->messages($form));
    }

    public function testParseRefusesAnythingThatIsNotFormData(): void
    {
        self::assertNull(PhotoCoordType::parse(null));
        self::assertNull(PhotoCoordType::parse('53.5,9.99'));
        self::assertNull(PhotoCoordType::parse(new Photo()));
        self::assertNull(PhotoCoordType::parse(['latitude' => 53.5, 'longitude' => 9.99]));
        self::assertNull(PhotoCoordType::parse(['latitude' => '53.5', 'longitude' => ['9.99']]));
    }

    public function testFieldsOfAPhotoWithPosition(): void
    {
        $photo = new Photo();
        $photo->setLatitude(53.5611)->setLongitude(9.9895);

        self::assertSame(['latitude' => '53.5611', 'longitude' => '9.9895'], PhotoCoordType::fieldsFor($photo));
    }

    public function testFieldsKeepEightDigitsAndNeverUseAnExponent(): void
    {
        $photo = new Photo();
        $photo->setLatitude(-0.00001234)->setLongitude(151.20929551);

        $fields = PhotoCoordType::fieldsFor($photo);

        self::assertSame(['latitude' => '-0.00001234', 'longitude' => '151.20929551'], $fields);
        // Was die Seite ausgibt, nimmt sie unveraendert wieder an.
        self::assertSame(['latitude' => -0.00001234, 'longitude' => 151.20929551], PhotoCoordType::parse($fields));
    }

    /** @return iterable<string, array{?float, ?float}> */
    public static function noPosition(): iterable
    {
        yield 'nichts' => [null, null];
        yield 'Null-Insel' => [0.0, 0.0];
        yield 'nur Breite' => [53.5, null];
        yield 'nur Laenge' => [null, 9.99];
        yield 'Breite 0' => [0.0, 9.99];
        yield 'Laenge 0' => [53.5, 0.0];
    }

    #[DataProvider('noPosition')]
    public function testFieldsOfAPhotoWithoutPositionAreEmpty(?float $latitude, ?float $longitude): void
    {
        $photo = new Photo();
        $photo->setLatitude($latitude)->setLongitude($longitude);

        self::assertSame(['latitude' => '', 'longitude' => ''], PhotoCoordType::fieldsFor($photo));
    }
}
