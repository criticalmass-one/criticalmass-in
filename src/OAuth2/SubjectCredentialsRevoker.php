<?php declare(strict_types=1);

namespace App\OAuth2;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use League\Bundle\OAuth2ServerBundle\Model\AbstractClient;
use League\Bundle\OAuth2ServerBundle\Service\CredentialsRevokerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Das Bundle sucht die Tokens eines Kontos nach User::getUserIdentifier(). In den
 * Tokens steht aber die Kennung aus {@see TokenSubject}.
 */
#[AsDecorator(decorates: CredentialsRevokerInterface::class)]
final readonly class SubjectCredentialsRevoker implements CredentialsRevokerInterface
{
    public function __construct(
        #[AutowireDecorated]
        private CredentialsRevokerInterface $inner,
        private EntityManagerInterface $entityManager,
        private TokenIssueLock $tokenIssueLock,
    ) {
    }

    public function revokeCredentialsForUser(UserInterface $user): void
    {
        $identifiers = $user instanceof User ? TokenSubject::allOf($user) : [$user->getUserIdentifier()];

        $this->entityManager->getConnection()->transactional(function () use ($identifiers): void {
            $this->tokenIssueLock->beforeRevoking();

            foreach ($identifiers as $identifier) {
                $this->inner->revokeCredentialsForUser(new InMemoryUser($identifier, null));
            }
        });
    }

    public function revokeCredentialsForClient(AbstractClient $client): void
    {
        $this->inner->revokeCredentialsForClient($client);
    }
}
