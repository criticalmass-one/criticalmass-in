<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;

class ApiTokenRevokeType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('revoke', SubmitType::class, [
            'label' => 'Widerrufen',
            'attr' => ['class' => 'btn btn-outline-danger btn-sm'],
        ]);
    }
}
