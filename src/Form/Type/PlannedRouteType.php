<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\PlannedRoute\PlannedRouteEditor;
use App\Entity\PlannedRoute;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SearchType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Der Routeneditor: Titel sichtbar, der Verlauf in versteckten Feldern, die der Editor im
 * Browser füllt. Ob die versteckten Felder zusammen eine Route ergeben, prüft der
 * PlannedRouteEditor; hier stehen nur die Größengrenzen.
 *
 * Ohne data_class: Ein abgelehnter Stand soll nicht schon in der Route stehen. `search`
 * ist das Feld der Ortssuche und wird nie gelesen.
 */
class PlannedRouteType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, [
                'label' => 'Titel',
                'constraints' => [
                    new Assert\NotBlank(message: 'Bitte gib einen Titel an.'),
                    new Assert\Length(max: PlannedRoute::MAX_TITLE_LENGTH),
                ],
            ])
            ->add('search', SearchType::class, [
                'label' => 'Ort',
                'required' => false,
                'mapped' => false,
            ])
            ->add('polyline', HiddenType::class, [
                'empty_data' => '',
                'constraints' => [
                    new Assert\NotBlank(message: PlannedRouteEditor::MESSAGE_TOO_SHORT),
                    new Assert\Length(max: PlannedRouteEditor::MAX_POLYLINE_LENGTH, maxMessage: PlannedRouteEditor::MESSAGE_TOO_MANY_POINTS),
                ],
            ])
            ->add('waypoints', HiddenType::class, [
                'empty_data' => '',
                'constraints' => [
                    new Assert\Length(max: PlannedRouteEditor::MAX_WAYPOINTS_LENGTH, maxMessage: PlannedRouteEditor::MESSAGE_TOO_MANY_WAYPOINTS),
                ],
            ])
            ->add('elevations', HiddenType::class, [
                'empty_data' => '',
                'required' => false,
                'constraints' => [
                    new Assert\Length(max: PlannedRouteEditor::MAX_ELEVATIONS_LENGTH, maxMessage: PlannedRouteEditor::MESSAGE_INVALID),
                ],
            ]);
    }
}
