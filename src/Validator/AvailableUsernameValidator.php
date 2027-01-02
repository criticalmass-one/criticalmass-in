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

        // Zu lange Namen lehnt schon das Formular ab.
        if (null === $username || '' === trim($username) || mb_strlen($username) > UsernameGuard::MAX_LENGTH) {
            return;
        }

        $former = $this->formerUsername($value);

        if ($former === $username) {
            return;
        }

        if (UsernameGuard::hasInvisibleCharacters($username)) {
            $this->context->buildViolation($constraint->invisibleMessage)->atPath('username')->addViolation();

            return;
        }

        // Den voreingestellten Namen tragen tausende Konten, er gibt niemanden vor.
        if (UsernameGuard::key(User::DEFAULT_USERNAME) === UsernameGuard::key($username)) {
            return;
        }

        $message = match (true) {
            $this->usernameGuard->isReserved($username) => $constraint->reservedMessage,
            $this->usernameGuard->isConfusable($username) => $constraint->confusableMessage,
            // Andere Schreibung des eigenen Namens: Er war schon vergeben, an dieses Konto.
            null !== $former && UsernameGuard::key($former) === UsernameGuard::key($username) => null,
            $this->usernameGuard->isTaken($username, $value) => $constraint->takenMessage,
            default => null,
        };

        if (null !== $message) {
            $this->context->buildViolation($message)->atPath('username')->addViolation();
        }
    }

    /**
     * Der gespeicherte Name, null bei neuen Konten. Geprueft wird nur, was sich
     * aendert: Ein Name aus der Zeit vor den heutigen Regeln steht dem uebrigen Profil
     * nicht im Weg. Auch eine andere Schreibung des eigenen Namens wird geprueft, sie
     * kann ein reserviertes Wort erst sichtbar machen („theadmin“, „The Admin“).
     */
    private function formerUsername(User $user): ?string
    {
        $manager = $this->registry->getManagerForClass(User::class);

        if (!$manager instanceof EntityManagerInterface || null === $user->getId()) {
            return null;
        }

        return $manager->getUnitOfWork()->getOriginalEntityData($user)['username'] ?? null;
    }
}
