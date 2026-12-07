<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Sammelaktionen der Prüfseite für hochgeladene Tracks.
 */
class TrackReviewBulkType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('confirmAll', SubmitType::class, [
                'label' => 'Alle Zuordnungen übernehmen',
                'attr' => ['class' => 'btn btn-success'],
            ])
            ->add('rejectUnresolved', SubmitType::class, [
                'label' => 'Alle ungeklärten verwerfen',
                'attr' => ['class' => 'btn btn-outline-danger'],
            ]);
    }
}
