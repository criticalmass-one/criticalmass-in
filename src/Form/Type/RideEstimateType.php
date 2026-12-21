<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use App\Entity\RideEstimate;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;

class RideEstimateType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('estimatedParticipants', IntegerType::class, [
                'required' => true,
                'attr' => ['min' => 0, 'max' => RideEstimate::MAX_ESTIMATED_PARTICIPANTS],
            ]);
    }

    public function getName(): string
    {
        return 'ride_estimate';
    }
}
