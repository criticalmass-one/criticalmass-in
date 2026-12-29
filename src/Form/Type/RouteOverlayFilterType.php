<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\RouteOverlay\CityRouteOverlayProvider;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Filter der Routen-Überlagerung einer Stadt. Beschreibt nur eine Ansicht:
 * GET, ohne CSRF und ohne Namensraum, damit die Adresse `?jahr=…&quelle=…` heißt.
 */
class RouteOverlayFilterType extends AbstractType
{
    public const string ALL_SOURCES = 'alle';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<int> $years */
        $years = $options['years'];

        $builder
            ->add('jahr', ChoiceType::class, [
                'label' => 'Jahr',
                'choices' => array_combine(array_map('strval', $years), $years),
                'placeholder' => 'Alle Jahre',
                'required' => false,
            ])
            ->add('quelle', ChoiceType::class, [
                'label' => 'Quelle',
                'choices' => [
                    'Alle' => self::ALL_SOURCES,
                    'Tracks' => CityRouteOverlayProvider::SOURCE_TRACKS,
                    'Critical Maps' => CityRouteOverlayProvider::SOURCE_CRITICAL_MAPS,
                ],
                'required' => true,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'method' => 'GET',
            'csrf_protection' => false,
            'years' => [],
        ]);
        $resolver->setAllowedTypes('years', 'array');
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
