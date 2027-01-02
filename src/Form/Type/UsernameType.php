<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\Profile\Username\UsernameGuard;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

class UsernameType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('username', TextType::class, [
                'empty_data' => '',
                'constraints' => [
                    new NotBlank(),
                    new Length(max: UsernameGuard::MAX_LENGTH, maxMessage: 'Der Benutzername darf höchstens {{ limit }} Zeichen haben.'),
                    new Regex(pattern: '/https?\:\/\//', match: false, message: 'Der Benutzername darf keine Url enthalten'),
                ],
            ]);
    }

    public function getName(): string
    {
        return 'user_username';
    }
}
