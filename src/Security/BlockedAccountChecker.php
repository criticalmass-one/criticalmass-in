<?php declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\LockedException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Laesst gesperrte Konten (User::$blockedAt) nicht hinein: bei der Anmeldung, in
 * laufenden Sitzungen (user_checker_on_refresh), mit API-Token und ueber MCP.
 *
 * User::$enabled spielt dabei keine Rolle, es ist kein Sperrkennzeichen.
 */
final class BlockedAccountChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof User && $user->isBlocked()) {
            $exception = new LockedException('Account is blocked.');
            $exception->setUser($user);

            throw $exception;
        }
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
    }
}
