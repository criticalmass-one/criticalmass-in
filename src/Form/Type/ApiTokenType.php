<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Entity\ApiToken;
use App\Security\ApiToken\ApiScope;
use App\Security\ApiToken\ApiTokenVariant;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotNull;

class ApiTokenType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, ['label' => 'Name', 'attr' => ['maxlength' => 100]])
            ->add('purpose', TextareaType::class, ['label' => 'Wofür brauchst du das Token?', 'attr' => ['maxlength' => 1000, 'rows' => 3]])
            ->add('variant', EnumType::class, [
                'class' => ApiTokenVariant::class,
                'choice_label' => static fn (ApiTokenVariant $variant): string => $variant->label(),
                'choice_attr' => static fn (ApiTokenVariant $variant): array => ['data-action' => 'api-token-form#update']
                    + (ApiTokenVariant::ReadOnly === $variant ? ['data-api-token-form-target' => 'readOnly'] : []),
                'label' => 'Was soll das Token dürfen?',
                'expanded' => true,
                'constraints' => [new NotNull(message: 'Bitte wähle eine der beiden Möglichkeiten.')],
            ])
            ->add('requestedScopes', EnumType::class, [
                'class' => ApiScope::class,
                'choice_label' => static fn (ApiScope $scope): string => $scope->label(),
                'choice_attr' => static fn (ApiScope $scope): array => $scope->isWrite() ? ['data-api-token-form-target' => 'write'] : [],
                'label' => 'Welche Rechte brauchst du?',
                'multiple' => true,
                'expanded' => true,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => ApiToken::class, 'attr' => ['data-controller' => 'api-token-form']]);
    }
}
