<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\IsTrue;

class AccountDeleteType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('confirmed', CheckboxType::class, [
            'label' => 'Mein Konto und meine persönlichen Daten endgültig löschen. Meine öffentlichen Beiträge bleiben ohne Namen stehen.',
            'constraints' => [new IsTrue(message: 'Bitte bestätige, dass dein Konto gelöscht werden soll.')],
        ]);
    }
}
