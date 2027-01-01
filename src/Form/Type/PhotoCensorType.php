<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\Image\PhotoManipulator\CensorAreaList;
use App\Entity\Photo;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Die Flaechen, die auf einem Foto unkenntlich gemacht werden: versteckte
 * Felder, die der Editor im Browser fuellt. `areas` ist eine JSON-Liste von
 * {x, y, width, height}, `width` und `height` die Masse des Bildes, auf dem
 * markiert wurde,
 * `image` die Kennung dieses Bildes ({@see imageKey()}).
 *
 * Ohne data_class. Ob die Felder zusammen brauchbare Flaechen ergeben, prueft
 * CensorAreaList — dieselbe Pruefung, die auch der PhotoManipulator anwendet.
 */
class PhotoCensorType extends AbstractType
{
    public const string MESSAGE_INVALID = 'Die Flächen sind ungültig.';
    public const string MESSAGE_CHANGED = 'Das Foto wurde inzwischen geändert.';
    public const string MESSAGE_EMPTY = 'Es ist keine Fläche markiert.';

    /** 50 Flaechen brauchen als JSON rund 3.000 Zeichen. */
    private const int MAX_AREAS_LENGTH = 8000;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('areas', HiddenType::class, [
                'empty_data' => '',
                'constraints' => [
                    new Assert\NotBlank(message: self::MESSAGE_EMPTY),
                    new Assert\Length(max: self::MAX_AREAS_LENGTH, maxMessage: self::MESSAGE_INVALID),
                ],
            ])
            ->add('width', HiddenType::class, [
                'empty_data' => '',
                'constraints' => [
                    new Assert\NotBlank(message: self::MESSAGE_INVALID),
                    new Assert\Regex(pattern: '/^[1-9][0-9]{0,4}$/', message: self::MESSAGE_INVALID),
                ],
            ])
            ->add('height', HiddenType::class, [
                'empty_data' => '',
                'constraints' => [
                    new Assert\NotBlank(message: self::MESSAGE_INVALID),
                    new Assert\Regex(pattern: '/^[1-9][0-9]{0,4}$/', message: self::MESSAGE_INVALID),
                ],
            ])
            ->add('image', HiddenType::class, ['empty_data' => '']);
    }

    /** Aendert sich mit jedem Drehen und Zensieren, weil das Bild dabei einen neuen Namen bekommt. */
    public static function imageKey(Photo $photo): string
    {
        return hash('xxh128', (string) $photo->getImageName());
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'constraints' => [new Assert\Callback(self::validateAreas(...))],
        ]);
    }

    /**
     * Die geprueften Flaechen aus den Formulardaten, oder null.
     *
     * @return array{areas: list<array{x: float, y: float, width: float, height: float}>, width: int, height: int}|null
     */
    public static function parse(mixed $data): ?array
    {
        if (!\is_array($data) || !\is_string($data['areas'] ?? null) || !\is_string($data['width'] ?? null) || !\is_string($data['height'] ?? null)) {
            return null;
        }

        if ('' === $data['areas'] || self::MAX_AREAS_LENGTH < \strlen($data['areas'])) {
            return null;
        }

        foreach (['width', 'height'] as $side) {
            if (1 !== preg_match('/^[1-9][0-9]{0,4}$/', $data[$side])) {
                return null;
            }
        }

        try {
            $decoded = json_decode($data['areas'], true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        $width = (int) $data['width'];
        $areas = CensorAreaList::parse($decoded, $width);

        return null === $areas ? null : ['areas' => $areas, 'width' => $width, 'height' => (int) $data['height']];
    }

    public static function validateAreas(mixed $data, ExecutionContextInterface $context): void
    {
        // Leere oder ueberlange Felder melden schon die Feldregeln.
        if (\is_array($data) && ('' === ($data['areas'] ?? '') || '' === ($data['width'] ?? '') || '' === ($data['height'] ?? ''))) {
            return;
        }

        if (null === self::parse($data)) {
            $context->buildViolation(self::MESSAGE_INVALID)->addViolation();
        }
    }
}
