<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Entity\Photo;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Die Position eines Fotos: zwei versteckte Felder, die die Karte im Browser
 * fuellt. Beide leer heisst "keine Position".
 *
 * Ohne data_class: Ein abgelehnter Stand soll nicht schon im Foto stehen. Der
 * Controller setzt die Werte erst, wenn parse() sie angenommen hat.
 */
class PhotoCoordType extends AbstractType
{
    public const string MESSAGE_INVALID = 'Die Position ist ungültig.';

    /** Dezimalzahl ohne Exponent, Leerraum oder Vorzeichen-Plus; mehr schreibt die Karte nicht. */
    private const string NUMBER = '/^-?(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,15})?$/D';

    private const array LIMITS = ['latitude' => 90.0, 'longitude' => 180.0];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach (array_keys(self::LIMITS) as $field) {
            // Ohne trim: Angenommen wird nur, was parse() Zeichen fuer Zeichen gelesen hat.
            $builder->add($field, HiddenType::class, ['empty_data' => '', 'trim' => false]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'constraints' => [new Assert\Callback(self::validatePosition(...))],
        ]);
    }

    /**
     * Die Felder fuer ein Foto, wie es jetzt gespeichert ist.
     *
     * @return array{latitude: string, longitude: string}
     */
    public static function fieldsFor(Photo $photo): array
    {
        $latitude = $photo->getLatitude();
        $longitude = $photo->getLongitude();

        // Wie Photo::punktNachfuehren(): Null und exakt 0 sind "keine Angabe".
        if (null === $latitude || null === $longitude || 0.0 === $latitude || 0.0 === $longitude) {
            return ['latitude' => '', 'longitude' => ''];
        }

        return ['latitude' => self::format($latitude), 'longitude' => self::format($longitude)];
    }

    /**
     * Die gepruefte Position aus den Formulardaten. Beide Werte null heisst
     * "Position entfernen"; ist die Eingabe unbrauchbar, kommt null zurueck.
     *
     * @return array{latitude: float, longitude: float}|array{latitude: null, longitude: null}|null
     */
    public static function parse(mixed $data): ?array
    {
        if (!\is_array($data)) {
            return null;
        }

        // Ein leeres verstecktes Feld kommt als null an.
        $latitude = $data['latitude'] ?? '';
        $longitude = $data['longitude'] ?? '';

        if (!\is_string($latitude) || !\is_string($longitude)) {
            return null;
        }

        if ('' === $latitude && '' === $longitude) {
            return ['latitude' => null, 'longitude' => null];
        }

        $fields = ['latitude' => $latitude, 'longitude' => $longitude];
        $position = [];

        foreach (self::LIMITS as $field => $limit) {
            if (1 !== preg_match(self::NUMBER, $fields[$field])) {
                return null;
            }

            $value = (float) $fields[$field];

            // Exakt 0 wertet das Foto als "keine Angabe" (Photo::punktNachfuehren());
            // die Zahl stuende dann ohne Geometrie in der Zeile.
            if (abs($value) > $limit || 0.0 === $value) {
                return null;
            }

            $position[$field] = $value;
        }

        return $position;
    }

    public static function validatePosition(mixed $data, ExecutionContextInterface $context): void
    {
        if (null === self::parse($data)) {
            $context->buildViolation(self::MESSAGE_INVALID)->addViolation();
        }
    }

    private static function format(float $value): string
    {
        $text = rtrim(rtrim(sprintf('%.8F', $value), '0'), '.');

        return '-0' === $text ? '0' : $text;
    }
}
