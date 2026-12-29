<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

class SocialNetworkProfileEditType extends SocialNetworkProfileType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var \ArrayObject<string, string> $unchanged */
        $unchanged = new \ArrayObject();

        $builder
            ->add('identifier', TextType::class, [
                'required' => true,
                'empty_data' => '',
                // Getrimmt wird im Normalisierer; eine unveraenderte Bestandskennung
                // bleibt dort Zeichen fuer Zeichen erhalten.
                'trim' => false,
                'constraints' => $this->identifierConstraints($unchanged),
            ])
            ->add('network', ChoiceType::class, [
                'choices' => $this->getNetworkList(),
            ]);

        $this->addIdentifierNormalizer($builder, $unchanged);
    }
}
