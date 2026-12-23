<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Die Filter der persönlichen Heatmap. Ausgewertet werden sie nur im Browser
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
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'method' => 'GET',
            'csrf_protection' => false,
            'years' => [],
            'cities' => [],
        ]);
        $resolver->setAllowedTypes('years', 'int[]');
        $resolver->setAllowedTypes('cities', 'string[]');
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
