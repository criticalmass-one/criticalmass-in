<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Nur ein Knopf — aber als Formular, damit der Export per POST mit CSRF-Token läuft.
 */
class DataExportType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('export', SubmitType::class, [
            'label' => 'Daten herunterladen',
            'attr' => ['class' => 'btn btn-primary'],
        ]);
    }
}
