<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\TextParser\TextLength;
use App\Entity\Ride;
use App\Enum\RideDisabledReasonEnum;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class RideDisableType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('disabledReason', EnumType::class, [
            'class' => RideDisabledReasonEnum::class,
            'choice_label' => static fn (RideDisabledReasonEnum $reason): string => ucfirst($reason->label()),
            'required' => true,
            'expanded' => true,
            'multiple' => false,
        ])
            ->add('disabledReasonMessage', TextareaType::class, [
                'required' => false,
                'attr' => ['maxlength' => TextLength::DESCRIPTION],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['validation_groups' => [Ride::DISABLE_VALIDATION_GROUP]]);
    }

    public function getName(): string
    {
        return 'ride_disable';
    }
}
