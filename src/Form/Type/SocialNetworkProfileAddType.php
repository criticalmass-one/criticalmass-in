<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

class SocialNetworkProfileAddType extends SocialNetworkProfileType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('identifier', TextType::class, [
                'required' => true,
                'constraints' => $this->identifierConstraints(),
            ])
            ->add('network', ChoiceType::class, [
                'choices' => $this->getNetworkList(),
                'placeholder' => '(automatisch erkennen)',
                'required' => false,
            ]);

        $this->addIdentifierNormalizer($builder);
    }
}
