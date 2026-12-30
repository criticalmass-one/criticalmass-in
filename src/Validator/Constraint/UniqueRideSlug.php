<?php declare(strict_types=1);

namespace App\Validator\Constraint;

use App\Validator\UniqueRideSlugValidator;
use Symfony\Component\Validator\Constraint;

#[\Attribute(\Attribute::TARGET_CLASS)]
class UniqueRideSlug extends Constraint
{
    public string $message = 'In dieser Stadt gibt es schon eine Tour mit diesem Slug.';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }

    public function validatedBy(): string
    {
        return UniqueRideSlugValidator::class;
    }
}
