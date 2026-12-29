<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Entfernen des Routenverlaufs einer Tour. Ohne Namensraum, damit das Token schlicht als
 * `_token` reist; die Token-ID `ride_route_remove_<Tour-ID>` gibt der Controller vor.
 */
class RideRouteRemoveType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('remove', SubmitType::class, [
            'label' => 'Entfernen',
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
