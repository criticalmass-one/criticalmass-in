<?php declare(strict_types=1);

namespace App\ValueResolver;

use App\Criticalmass\City\CityVisibility;
use App\Entity\City;
use App\Entity\CitySlug;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class CityValueResolver implements ValueResolverInterface
{
    use RequestParameterTrait;

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly CityVisibility $cityVisibility,
    ) {

    }

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== City::class
            || $argument->getName() !== 'city'
        ) {
            return [];
        }

        $citySlug = $this->registry->getRepository(CitySlug::class)->findOneBySlug(
            $this->getRequestParameter($request, 'citySlug')
        );

        if (!$citySlug && $argument->isNullable()) {
            return [];
        }

        if (!$citySlug && !$argument->isNullable()) {
            throw new NotFoundHttpException('City not found');
        }

        $city = $citySlug->getCity();

        if (!$city && !$argument->isNullable()) {
            throw new NotFoundHttpException('Ride not found');
        }

        // Auch bei optionalem Argument: Eine abgeschaltete Stadt ist nicht dasselbe
        // wie keine, sonst lieferte ein Filter ploetzlich alle Staedte.
        if ($city && !$this->cityVisibility->isVisible($city)) {
            throw new NotFoundHttpException('City not found');
        }

        return [$city];
    }
}
