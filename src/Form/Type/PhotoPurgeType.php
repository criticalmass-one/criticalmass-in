<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Knopf zum endgültigen Löschen der Bilddateien eines Fotos. Wird je Foto unter
 * eigenem Namen erzeugt (`photo_purge_<id>`), damit jedes ein eigenes CSRF-Token hat.
 */
class PhotoPurgeType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('purge', SubmitType::class, [
            'label' => 'Endgültig löschen',
            'attr' => ['class' => 'btn btn-outline-danger btn-sm'],
        ]);
    }
}
