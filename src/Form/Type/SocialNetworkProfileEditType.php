<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

class SocialNetworkProfileEditType extends SocialNetworkProfileType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('identifier', TextType::class, [
                'required' => true,
                'empty_data' => '',
                'constraints' => $this->identifierConstraints(),
            ])
            ->add('network', ChoiceType::class, [
                'choices' => $this->getNetworkList(),
            ]);

        $this->addIdentifierNormalizer($builder);
    }
}
