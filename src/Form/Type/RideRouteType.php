<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Entity\PlannedRoute;
use App\Entity\User;
use App\Repository\PlannedRouteRepository;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Routenverlauf einer Tour: genau eine von zwei Quellen — eine GPX-Datei oder eine
 * eigene private Route.
 *
 * Das zweite Feld gibt es nur, wenn der Controller mit `planned_route_owner` das Konto
 * nennt (er tut das nur mit ROLE_ACTIVITIES). Es ist ein EntityType, dessen Abfrage auf
 * dieses Konto festgelegt ist: Eine fremde Nummer im abgesendeten Formular ist keine
 * gültige Auswahl. Der RideRouteManager prüft den Besitz danach noch einmal.
 *
 * `ValidTrackFile` gehört wie beim Import nicht an das Dateifeld (verlangt Zeiten).
 */
class RideRouteType extends AbstractType
{
    public const string MESSAGE_ONE_SOURCE = 'Bitte wähle entweder eine GPX-Datei oder eine deiner Routen.';

    /** So viele eigene Routen stehen höchstens zur Auswahl, die zuletzt geänderten zuerst. */
    public const int MAX_CHOICES = 100;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $owner = $options['planned_route_owner'];

        $builder->add('file', FileType::class, [
            'label' => 'GPX-Datei',
            'required' => !$owner instanceof User,
            'attr' => ['accept' => '.gpx,.gz,application/gpx+xml'],
            'constraints' => [
                new Assert\File(
                    maxSize: '20M',
                    mimeTypes: ['application/gpx+xml', 'application/xml', 'text/xml', 'text/plain', 'application/gzip', 'application/x-gzip'],
                    mimeTypesMessage: PlannedRouteImporter::MESSAGE_NOT_GPX,
                ),
            ],
        ]);

        if ($owner instanceof User) {
            $builder->add('plannedRoute', EntityType::class, [
                'class' => PlannedRoute::class,
                'label' => 'Eigene Route',
                'required' => false,
                'placeholder' => '',
                'choice_label' => static fn (PlannedRoute $plannedRoute): string => sprintf('%s (%s km)', $plannedRoute->getTitle(), number_format($plannedRoute->getDistance(), 1, ',', '.')),
                'query_builder' => static fn (PlannedRouteRepository $repository): QueryBuilder => $repository->createListQueryBuilder($owner)->setMaxResults(self::MAX_CHOICES),
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'planned_route_owner' => null,
            'constraints' => [new Assert\Callback(self::validateSource(...))],
        ]);
        $resolver->setAllowedTypes('planned_route_owner', ['null', User::class]);
    }

    /**
     * Genau eine Quelle: nicht keine und nicht beide.
     */
    public static function validateSource(mixed $data, ExecutionContextInterface $context): void
    {
        $data = is_array($data) ? $data : [];
        $hasChoice = $context->getObject()?->has('plannedRoute') ?? false;
        $sources = (null !== ($data['file'] ?? null) ? 1 : 0) + (null !== ($data['plannedRoute'] ?? null) ? 1 : 0);

        if (1 === $sources) {
            return;
        }

        $context
            ->buildViolation($hasChoice ? self::MESSAGE_ONE_SOURCE : PlannedRouteImporter::MESSAGE_NOT_GPX)
            ->atPath('[file]')
            ->addViolation();
    }
}
