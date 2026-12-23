<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Entity\ApiToken;
use App\Security\ApiToken\ApiScope;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class ApiTokenType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, ['label' => 'Name', 'attr' => ['maxlength' => 100]])
            ->add('purpose', TextareaType::class, ['label' => 'Zweck', 'attr' => ['maxlength' => 1000, 'rows' => 3]])
            ->add('requestedScopes', EnumType::class, [
                'class' => ApiScope::class,
                'choice_label' => static fn (ApiScope $scope): string => $scope->label(),
                'label' => 'Gewünschte Rechte',
                'multiple' => true,
                'expanded' => true,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => ApiToken::class]);
    }
}
