<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Löschen einer privaten Route. Ohne Namensraum, damit das Token schlicht als `_token`
 * reist; die Token-ID `planned_route_delete_<id>` gibt der Controller je Route vor.
 */
class PlannedRouteDeleteType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('delete', SubmitType::class, [
            'label' => 'Löschen',
            'attr' => ['class' => 'btn btn-outline-danger btn-sm'],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'csrf_field_name' => '_token',
        ]);
    }

    public function getBlockPrefix(): string
    {
        return '';
    }
}
