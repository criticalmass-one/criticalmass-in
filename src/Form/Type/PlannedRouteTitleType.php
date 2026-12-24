<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Entity\PlannedRoute;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Titel einer privaten Route. Ohne data_class: Ein abgelehnter Titel soll nicht schon in
 * der Route stehen, wenn die Seite mit dem Fehler neu gezeichnet wird.
 */
class PlannedRouteTitleType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('title', TextType::class, [
            'label' => 'Titel',
            'constraints' => [
                new Assert\NotBlank(message: 'Bitte gib einen Titel an.'),
                new Assert\Length(max: PlannedRoute::MAX_TITLE_LENGTH),
            ],
        ]);
    }
}
