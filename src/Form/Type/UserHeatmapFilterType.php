<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Enum\ActivitySport;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Die Filter der persönlichen Heatmaps (Tracks und Aktivitäten). Ausgewertet werden sie nur im Browser
 * (user_heatmap_controller.js), der sie auch in die Adresse schreibt.
 */
class UserHeatmapFilterType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('year', ChoiceType::class, [
                'label' => 'Jahr',
                'choices' => array_combine($options['years'], $options['years']),
                'choice_translation_domain' => false,
                'placeholder' => 'Alle Jahre',
                'required' => false,
            ])
            ->add('from', DateType::class, ['label' => 'Von', 'widget' => 'single_text', 'required' => false])
            ->add('until', DateType::class, ['label' => 'Bis', 'widget' => 'single_text', 'required' => false]);

        if (count($options['cities']) > 1) {
            $builder->add('city', ChoiceType::class, [
                'label' => 'Stadt',
                'choices' => array_combine($options['cities'], $options['cities']),
                'choice_translation_domain' => false,
                'placeholder' => 'Alle Städte',
                'required' => false,
            ]);
        }

        if (count($options['sports']) > 1) {
            $builder->add('sport', EnumType::class, [
                'label' => 'Sportart',
                'class' => ActivitySport::class,
                'choices' => $options['sports'],
                'choice_label' => static fn (ActivitySport $sport): string => $sport->label(),
                'choice_translation_domain' => false,
                'placeholder' => 'Alle Sportarten',
                'required' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'method' => 'GET',
            'csrf_protection' => false,
            'years' => [],
            'cities' => [],
            'sports' => [],
        ]);
        $resolver->setAllowedTypes('years', 'int[]');
        $resolver->setAllowedTypes('cities', 'string[]');
        $resolver->setAllowedTypes('sports', ActivitySport::class . '[]');
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
