<?php declare(strict_types=1);

namespace App\Form\Type;

use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Entity\PlannedRoute;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * GPX-Datei für eine private Route. Geprüft werden hier nur Größe und Dateiart; ob die
 * Datei einen Verlauf enthält, entscheidet der PlannedRouteImporter. `ValidTrackFile`
 * gehört nicht an dieses Feld: Der Validator verlangt Trackpunkte mit Zeit, Routen aus
 * einem Planer haben keine.
 */
class PlannedRouteImportType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('file', FileType::class, [
                'label' => 'GPX-Datei',
                'attr' => ['accept' => '.gpx,.gz,application/gpx+xml'],
                'constraints' => [
                    new Assert\NotNull(message: PlannedRouteImporter::MESSAGE_NOT_GPX),
                    new Assert\File(
                        maxSize: '20M',
                        mimeTypes: ['application/gpx+xml', 'application/xml', 'text/xml', 'text/plain', 'application/gzip', 'application/x-gzip'],
                        mimeTypesMessage: PlannedRouteImporter::MESSAGE_NOT_GPX,
                    ),
                ],
            ])
            ->add('title', TextType::class, [
                'label' => 'Titel',
                'required' => false,
                'constraints' => [new Assert\Length(max: PlannedRoute::MAX_TITLE_LENGTH)],
            ]);
    }
}
