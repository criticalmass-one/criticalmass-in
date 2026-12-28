<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\PlannedRoute\PlannedRouteEditor;
use App\Criticalmass\PlannedRoute\Routing\RoutingPreference;
use App\Criticalmass\PlannedRoute\Routing\RoutingProfile;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\SearchType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Der Routeneditor: der Verlauf in versteckten Feldern, die der Editor im Browser füllt.
 * Ob die versteckten Felder zusammen eine Route ergeben, prüft der PlannedRouteEditor;
 * hier stehen nur die Größengrenzen. Einen Titel hat das Formular nicht: Eine neue Route
 * bekommt ihn vom Controller, geändert wird er auf der Ansicht (PlannedRouteTitleType).
 *
 * Ohne data_class: Ein abgelehnter Stand soll nicht schon in der Route stehen. `search`
 * ist das Feld der Ortssuche und wird nie gelesen. `profile` ist das Profil, mit dem der
 * Routing-Dienst rechnet — nur Namen aus der Liste, fehlt das Feld, gilt der Standard.
 * Für `preference`, die Streckenführung, gilt dasselbe.
 */
class PlannedRouteType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('search', SearchType::class, [
                'label' => 'Ort',
                'required' => false,
                'mapped' => false,
            ])
            ->add('profile', ChoiceType::class, [
                'label' => 'Profil',
                'choices' => RoutingProfile::choices(),
                'empty_data' => RoutingProfile::DEFAULT->value,
                'placeholder' => false,
            ])
            ->add('preference', ChoiceType::class, [
                'label' => 'Streckenführung',
                'choices' => RoutingPreference::choices(),
                'empty_data' => RoutingPreference::DEFAULT->value,
                'placeholder' => false,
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
