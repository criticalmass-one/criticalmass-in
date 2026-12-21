<?php declare(strict_types=1);

namespace App\Validator;

use App\Criticalmass\Image\Guard\ImageBombGuard;
use App\Criticalmass\Image\Guard\UnsafeImageException;
use App\Validator\Constraint\SafeImage;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

class SafeImageValidator extends ConstraintValidator
{
    public function __construct(
        private readonly ImageBombGuard $guard = new ImageBombGuard(),
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof SafeImage) {
            throw new UnexpectedTypeException($constraint, SafeImage::class);
        }

        if (null === $value || '' === $value) {
            return;
        }

        if (!$value instanceof File) {
            throw new UnexpectedTypeException($value, File::class);
        }

        try {
            $this->guard->inspectFile($value->getPathname());
        } catch (UnsafeImageException $exception) {
            $this->context->buildViolation($constraint->message)
                ->setParameter('{{ reason }}', $exception->getMessage())
                ->addViolation();
        }
    }
}
