<?php declare(strict_types=1);

namespace App\OAuth2;

use App\Entity\User;
use League\Bundle\OAuth2ServerBundle\Converter\UserConverterInterface;
use League\Bundle\OAuth2ServerBundle\Entity\User as UserEntity;
use League\OAuth2\Server\Entities\UserEntityInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Setzt beim Autorisieren die Kennung aus {@see TokenSubject} in Code und Tokens.
 */
#[AsAlias(UserConverterInterface::class)]
final readonly class SubjectUserConverter implements UserConverterInterface
{
    public function __construct(
        private TokenSubject $tokenSubject,
    ) {
    }

    public function toLeague(UserInterface $user): UserEntityInterface
    {
        if (!$user instanceof User) {
            throw new \LogicException(sprintf('Cannot issue OAuth2 tokens for "%s".', get_debug_type($user)));
        }

        $userEntity = new UserEntity();
        $userEntity->setIdentifier($this->tokenSubject->of($user));

        return $userEntity;
    }
}
