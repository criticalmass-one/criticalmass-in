<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use App\Entity\RideEstimate;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotNull;

class RideEstimateType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('estimatedParticipants', IntegerType::class, [
                'required' => true,
                'attr' => ['min' => 0, 'max' => RideEstimate::MAX_ESTIMATED_PARTICIPANTS],
                'constraints' => [new NotNull(message: 'Bitte gib eine Teilnehmerzahl an.')],
            ]);
    }

    public function getName(): string
    {
        return 'ride_estimate';
    }
}
