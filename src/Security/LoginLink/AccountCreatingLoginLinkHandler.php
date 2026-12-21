<?php declare(strict_types=1);

namespace App\Security\LoginLink;

use App\Criticalmass\Mail\EmailNormalizer;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Address;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\LoginLink\Exception\InvalidLoginLinkException;
use Symfony\Component\Security\Http\LoginLink\LoginLinkDetails;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandlerInterface;

/**
 * Legt ein neues Konto erst an, wenn der Link aus der Mail geoeffnet wird. Das
 * Absenden des Login-Formulars allein hinterlaesst nichts in der Datenbank.
 */
#[AsDecorator('security.authenticator.login_link_handler.main')]
class AccountCreatingLoginLinkHandler implements LoginLinkHandlerInterface
{
    public function __construct(
        private readonly LoginLinkHandlerInterface $inner,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $userRepository,
    ) {
    }

    /**
     * @param array<string, \Stringable|scalar> $parameters
     */
    public function createLoginLink(UserInterface $user, ?Request $request = null, ?int $lifetime = null, array $parameters = []): LoginLinkDetails
    {
        // @phpstan-ignore arguments.count ($parameters steht im Interface bisher nur als Kommentar)
        return $this->inner->createLoginLink($user, $request, $lifetime, $parameters);
    }

    public function consumeLoginLink(Request $request): UserInterface
    {
        try {
            return $this->inner->consumeLoginLink($request);
        } catch (InvalidLoginLinkException $exception) {
            $userNotFound = $exception->getPrevious();

            // Symfony prueft Signatur und Ablauf, bevor es das Konto sucht: Fehlt
            // nur das Konto, stammt der Link von uns und ist noch gueltig.
            if (!$userNotFound instanceof UserNotFoundException || !$userNotFound->getUserIdentifier()) {
                throw $exception;
            }

            $email = $userNotFound->getUserIdentifier();

            // Nur eine echte Adresse wird zum Konto, und keine zweite Schreibweise
            // einer Adresse, die schon ein Konto hat (Sicherheitspruefung F21). Neue
            // Links tragen die Adresse ohnehin normalisiert; das faengt Links ab, die
            // vor dieser Pruefung verschickt wurden.
            if (!$this->isAcceptableNewAccountEmail($email)) {
                throw $exception;
            }

            $this->entityManager->persist(User::forEmail($email));
            $this->entityManager->flush();

            return $this->inner->consumeLoginLink($request);
        }
    }

    private function isAcceptableNewAccountEmail(string $email): bool
    {
        if ($email !== EmailNormalizer::normalize($email)) {
            return false;
        }

        try {
            new Address($email);
        } catch (\Throwable) {
            return false;
        }

        return !$this->userRepository->isEmailTaken($email);
    }
}
