<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\Image\PhotoPlacement\PhotoPositionList;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Die Positionen mehrerer Fotos einer Tour: ein verstecktes Feld, das die
 * Karte im Browser fuellt — eine JSON-Liste von {id, latitude, longitude} mit
 * nur den Fotos, deren Position sich geaendert hat.
 *
 * Ein Feld statt einer Sammlung von Feldern je Foto: Zwei Felder je Foto
 * stossen bei grossen Touren an max_input_vars, und ein Foto, das in der
 * Anfrage fehlt, gaelte in einer Sammlung als geleert.
 *
 * Ohne data_class. Der Controller schreibt erst, wenn parse() die Liste
 * angenommen hat und jedes Foto zur Tour und zum Absender gehoert.
 */
class PhotoPositionsType extends AbstractType
{
    public const string MESSAGE_INVALID = 'Die Positionen sind ungültig.';
    public const string MESSAGE_EMPTY = 'Es ist keine Position geändert.';

    /** 2.000 Eintraege brauchen als JSON rund 130.000 Zeichen. */
    private const int MAX_LENGTH = 200000;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('positions', HiddenType::class, [
            'empty_data' => '',
            'trim' => false,
            'invalid_message' => self::MESSAGE_INVALID,
            'constraints' => [
                new Assert\NotBlank(message: self::MESSAGE_EMPTY),
                new Assert\Length(max: self::MAX_LENGTH, maxMessage: self::MESSAGE_INVALID),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'constraints' => [new Assert\Callback(self::validatePositions(...))],
        ]);
    }

    /**
     * Die gepruefte Liste aus den Formulardaten, oder null.
     *
     * @return list<array{id: int, latitude: float, longitude: float}|array{id: int, latitude: null, longitude: null}>|null
     */
    public static function parse(mixed $data): ?array
    {
        $positions = \is_array($data) ? ($data['positions'] ?? null) : null;

        if (!\is_string($positions) || '' === $positions || self::MAX_LENGTH < \strlen($positions)) {
            return null;
        }

        try {
            $decoded = json_decode($positions, true, 3, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return PhotoPositionList::parse($decoded);
    }

    public static function validatePositions(mixed $data, ExecutionContextInterface $context): void
    {
        // Ein leeres oder ueberlanges Feld meldet schon die Feldregel.
        $positions = \is_array($data) ? ($data['positions'] ?? '') : '';

        if (null === $positions || '' === $positions || (\is_string($positions) && self::MAX_LENGTH < \strlen($positions))) {
            return;
        }

        if (null === self::parse($data)) {
            $context->buildViolation(self::MESSAGE_INVALID)->addViolation();
        }
    }
}
