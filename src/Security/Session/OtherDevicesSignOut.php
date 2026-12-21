<?php declare(strict_types=1);

namespace App\Security\Session;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;

/**
 * Meldet ein Konto auf allen anderen Geraeten ab, dieses bleibt angemeldet.
 *
 * Erneuert den Sicherheitsstempel (User::renewSecurityStamp()). Danach passt
 * kein altes Remember-me-Cookie mehr (Signatur ueber
 * User::getRememberMeFingerprint()), und jede andere Sitzung endet beim
 * naechsten Aufruf, weil Symfony den Stempel als Passwort vergleicht. Die
 * eigene Sitzung haelt das Konto-Objekt mit dem neuen Stempel und bleibt; ein
 * eigenes Remember-me-Cookie wird neu ausgestellt.
 */
final class OtherDevicesSignOut
{
    private const string REMEMBER_ME_COOKIE = 'REMEMBERME';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RememberMeHandlerInterface $rememberMeHandler,
    ) {
    }

    public function signOut(User $user, Request $request): void
    {
        $user->renewSecurityStamp();
        $this->entityManager->flush();

        if ($request->hasSession()) {
            $request->getSession()->migrate(true);
        }

        if ($request->cookies->has(self::REMEMBER_ME_COOKIE)) {
            $this->rememberMeHandler->createRememberMeCookie($user);
        }
    }
}
