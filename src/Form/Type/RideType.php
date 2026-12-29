<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\TextParser\TextLength;
use App\Entity\Ride;
use App\Enum\RideTypeEnum;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

class RideType extends AbstractType
{
    protected TokenStorageInterface $tokenStorage;

    public function __construct(TokenStorageInterface $tokenStorage)
    {
        $this->tokenStorage = $tokenStorage;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var Ride $ride */
        $ride = $builder->getData();

        /** @var string $timezone */
        $timezone = $ride->getCity()->getTimezone();

        $builder
            ->add('title', TextType::class, ['required' => true])
            ->add('description', TextareaType::class, ['required' => false, 'attr' => ['maxlength' => TextLength::DESCRIPTION]])
            ->add('dateTime', DateTimeType::class, [
                'model_timezone' => 'UTC',
                'view_timezone' => $timezone,
                'date_widget' => 'single_text',
                'time_widget' => 'single_text',
                'html5' => true,
                'compound' => true
            ])
            ->add('location', TextType::class, ['required' => false])
            ->add('latitude', HiddenType::class, ['required' => false])
            ->add('longitude', HiddenType::class, ['required' => false])
            ->add('rideType', EnumType::class, [
                'class' => RideTypeEnum::class,
                'choice_label' => static fn (RideTypeEnum $t) => $t->label(),
                'required' => true,
            ]);

        if (!$ride->isEnabled() && (!$ride->isDisabledByModeration() || $this->isAdmin())) {
            $builder->add('enabled', CheckboxType::class, ['required' => false]);
        }

        if ($this->isAdmin()) {
            $builder->add('slug', TextType::class, ['required' => false]);
        }

        $builder->add('save', SubmitType::class);
    }

    protected function isAdmin(): bool
    {
        return in_array('ROLE_ADMIN', $this->tokenStorage->getToken()->getRoleNames());
    }

    public function getName(): string
    {
        return 'ride';
    }
}
