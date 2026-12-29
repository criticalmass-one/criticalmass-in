<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Security\ApiToken\ApiScope;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Entscheidung ueber ein Token: ein Haken je beantragtem Recht, kein Haken heisst abgelehnt.
 */
class ApiTokenDecisionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('grantedScopes', EnumType::class, [
                'class' => ApiScope::class,
                'choices' => $options['requested_scopes'],
                'choice_label' => static fn (ApiScope $scope): string => $scope->label(),
                'label' => false,
                'multiple' => true,
                'expanded' => true,
            ])
            ->add('save', SubmitType::class, [
                'label' => 'Entscheidung speichern',
                'attr' => ['class' => 'btn btn-primary btn-sm'],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('requested_scopes');
        $resolver->setAllowedTypes('requested_scopes', 'array');
    }
}
