<?php declare(strict_types=1);

namespace Tests\Form;

use App\Criticalmass\PlannedRoute\PlannedRouteImporter;
use App\Form\Type\PlannedRouteImportType;
use App\Form\Type\RideRouteType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Validation;

/**
 * Der Import einer privaten Route und der Routenverlauf einer Tour füttern denselben
 * Importer — also nehmen beide Formulare dieselben Dateien an.
 */
class RouteUploadFieldTest extends TypeTestCase
{
    protected function getExtensions(): array
    {
        return [new ValidatorExtension(Validation::createValidator())];
    }

    public function testBothFormsAcceptTheSameFiles(): void
    {
        foreach ([PlannedRouteImportType::class, RideRouteType::class] as $type) {
            $config = $this->factory->create($type)->get('file')->getConfig();

            $this->assertSame(PlannedRouteImporter::UPLOAD_ACCEPT, $config->getOption('attr')['accept'] ?? null, $type);

            $fileConstraints = array_values(array_filter(
                $config->getOption('constraints'),
                static fn (object $constraint): bool => $constraint instanceof File,
            ));

            $this->assertCount(1, $fileConstraints, $type);
            $this->assertSame(20_000_000, $fileConstraints[0]->maxSize, $type);
            $this->assertSame(PlannedRouteImporter::UPLOAD_MIME_TYPES, $fileConstraints[0]->mimeTypes, $type);
            $this->assertSame(PlannedRouteImporter::MESSAGE_NOT_GPX, $fileConstraints[0]->mimeTypesMessage, $type);
        }
    }
}
