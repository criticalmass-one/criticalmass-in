<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Enum\ActivitySport;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Filter der Aktivitätenliste. Beschreibt nur eine Ansicht, deshalb GET, ohne
 * CSRF-Token und ohne Namensraum: Die Adresse heißt `?sport=ride&year=2026`.
 */
class ActivityFilterType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('sport', EnumType::class, [
                'label' => 'Sportart',
                'class' => ActivitySport::class,
                'choices' => $options['sports'],
                'choice_label' => static fn (ActivitySport $sport): string => $sport->label(),
                'placeholder' => 'Alle Sportarten',
                'required' => false,
            ])
            ->add('year', ChoiceType::class, [
                'label' => 'Jahr',
                'choices' => array_combine($options['years'], $options['years']),
                'placeholder' => 'Alle Jahre',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'method' => 'GET',
            'csrf_protection' => false,
            'sports' => [],
            'years' => [],
        ]);

        $resolver->setAllowedTypes('sports', 'array');
        $resolver->setAllowedTypes('years', 'array');
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
