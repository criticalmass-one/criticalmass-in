<?php declare(strict_types=1);

namespace App\Validator;

use App\Criticalmass\Profile\Username\UsernameGuard;
use App\Entity\User;
use App\Validator\Constraint\AvailableUsername;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

class AvailableUsernameValidator extends ConstraintValidator
{
    public function __construct(
        private readonly UsernameGuard $usernameGuard,
        private readonly ManagerRegistry $registry,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof AvailableUsername) {
            throw new UnexpectedTypeException($constraint, AvailableUsername::class);
        }

        if (!$value instanceof User) {
            return;
        }

        $username = $value->getUsername();

        if (null === $username || '' === trim($username) || !$this->hasChanged($value, $username)) {
            return;
        }

        // Den voreingestellten Namen tragen tausende Konten, er gibt niemanden vor.
        if (UsernameGuard::key(User::DEFAULT_USERNAME) === UsernameGuard::key($username)) {
            return;
        }

        $message = match (true) {
            $this->usernameGuard->isReserved($username) => $constraint->reservedMessage,
            $this->usernameGuard->isConfusable($username) => $constraint->confusableMessage,
            $this->usernameGuard->isTaken($username, $value) => $constraint->takenMessage,
            default => null,
        };

        if (null !== $message) {
            $this->context->buildViolation($message)->atPath('username')->addViolation();
        }
    }

    /**
     * Nur neue Konten und geaenderte Namen werden geprueft. Ein reiner Wechsel der
     * Gross-/Kleinschreibung oder der Unicode-Form am eigenen Namen bleibt erlaubt.
     */
    private function hasChanged(User $user, string $username): bool
    {
        $manager = $this->registry->getManagerForClass(User::class);

        if (!$manager instanceof EntityManagerInterface || null === $user->getId()) {
            return true;
        }

        $original = $manager->getUnitOfWork()->getOriginalEntityData($user);

        if (!\array_key_exists('username', $original)) {
            return true;
        }

        return UsernameGuard::key((string) $original['username']) !== UsernameGuard::key($username);
    }
}
