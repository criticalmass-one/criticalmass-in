<?php declare(strict_types=1);

namespace App\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

class UserEmailType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('email', EmailType::class, [
            'constraints' => [
                new Assert\NotBlank(message: 'Bitte gib eine E-Mail-Adresse an.'),
                new Assert\Email(message: 'Das ist keine gültige E-Mail-Adresse.', mode: Assert\Email::VALIDATION_MODE_STRICT),
                new Assert\Length(max: 255),
            ],
        ]);
    }
}
