<?php declare(strict_types=1);

namespace App\ValueResolver;

use App\Entity\Ride;
use App\Repository\RideRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class RideValueResolver implements ValueResolverInterface
{
    use RequestParameterTrait;

    public function __construct(
        private readonly ManagerRegistry $registry
    ) {

    }

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if (
            $argument->getType() !== Ride::class
            || $argument->getName() !== 'ride'
        ) {
            return [];
        }

        $ride = $this->findRideById($request) ?? $this->findRideBySlugs($request);

        if (!$ride && !$argument->isNullable()) {
            throw new NotFoundHttpException('Ride not found');
        }

        return [$ride];
    }

    private function guessDateTime(string $rideDate): ?\DateTimeInterface
    {
        $parts = explode('-', $rideDate);

        try {
            return match (count($parts)) {
                2 => new \DateTime("{$parts[0]}-{$parts[1]}-01"),
                3 => new \DateTime("{$parts[0]}-{$parts[1]}-{$parts[2]}"),
                default => null,
            };
        } catch (\Exception) {
            return null;
        }
    }

    private function findRideById(Request $request): ?Ride
    {
        $rideId = $this->getRequestParameter($request, 'rideId');
        return $rideId ? $this->registry->getRepository(Ride::class)->find($rideId) : null;
    }

    private function findRideBySlugs(Request $request): ?Ride
    {
        $citySlug = $this->getRequestParameter($request, 'citySlug');
        $rideIdentifier = $this->getRequestParameter($request, 'rideIdentifier');

        if (!$citySlug || !$rideIdentifier) {
            return null;
        }

        $rideIdentifier = rtrim($rideIdentifier, '-');

        preg_match('/^([0-9]{4})\-([0-9]{1,2})(?:\-?)([0-9]{1,2})?$/', $rideIdentifier, $matches);

        // Slug und Tour in einer Abfrage aufloesen statt erst den CitySlug und dann die Tour zu laden
        /** @var RideRepository $rideRepository */
        $rideRepository = $this->registry->getRepository(Ride::class);

        if (count($matches) === 0) {
            return $rideRepository->findOneByCitySlugAndSlug($citySlug, $rideIdentifier);
        }

        $rideDateTime = $this->guessDateTime($rideIdentifier);

        // Ungueltiges Datum: frueher lief das bei unbekannter Stadt auf null (404), daher hier ebenso
        if (!$rideDateTime instanceof \DateTime) {
            return null;
        }

        if (count($matches) === 3) {
            return $rideRepository->findFirstByCitySlugAndMonth($citySlug, $rideDateTime);
        }

        if (count($matches) === 4) {
            return $rideRepository->findOneByCitySlugAndDay($citySlug, $rideDateTime);
        }

        return null;
    }
}
