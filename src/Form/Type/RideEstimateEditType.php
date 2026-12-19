<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;

class RideEstimateEditType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('estimatedParticipants', IntegerType::class, [
                'required' => true,
                'attr' => ['min' => 0],
            ])
            ->add('dateTime', DateTimeType::class, [
                'required' => true,
                'widget' => 'single_text',
            ]);
    }
}
