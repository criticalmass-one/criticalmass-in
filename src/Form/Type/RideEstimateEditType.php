<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Entity\RideEstimate;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotNull;

class RideEstimateEditType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('estimatedParticipants', IntegerType::class, [
                'required' => true,
                'attr' => ['min' => 0, 'max' => RideEstimate::MAX_ESTIMATED_PARTICIPANTS],
                'constraints' => [new NotNull(message: 'Bitte gib eine Teilnehmerzahl an.')],
            ])
            ->add('dateTime', DateTimeType::class, [
                'required' => true,
                'widget' => 'single_text',
            ]);
    }
}
