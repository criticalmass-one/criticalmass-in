<?php declare(strict_types=1);

namespace App\Validator;

use App\Entity\Ride;
use App\Repository\RideRepository;
use App\Validator\Constraint\UniqueRideSlug;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Der Slug einer Tour ist je Stadt eindeutig, weil die Adresse nur diese beiden kennt.
 *
 * Geprueft wird ein neuer oder geaenderter Slug. Touren, die sich im Bestand einen Slug
 * teilen, lassen sich so weiter bearbeiten; deshalb gibt es auch keinen Unique-Index.
 */
class UniqueRideSlugValidator extends ConstraintValidator
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RideRepository $rideRepository,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof UniqueRideSlug) {
            throw new UnexpectedTypeException($constraint, UniqueRideSlug::class);
        }

        if (!$value instanceof Ride || !$value->getSlug() || null === $value->getCity()?->getId()) {
            return;
        }

        $stored = $this->entityManager->getUnitOfWork()->getOriginalEntityData($value);

        if (($stored['slug'] ?? null) === $value->getSlug()) {
            return;
        }

        if ($this->rideRepository->isSlugTaken($value->getCity(), $value->getSlug(), $value->getId())) {
            $this->context->buildViolation($constraint->message)->atPath('slug')->addViolation();
        }
    }
}
