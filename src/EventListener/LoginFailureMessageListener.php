<?php declare(strict_types=1);

namespace App\EventListener;

use HWI\Bundle\OAuthBundle\Security\Http\Authenticator\OAuthAuthenticator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Zeigt eigene, für Besucher geschriebene Fehler der Facebook-/Strava-Anmeldung auf /login an.
 *
 * Der Fehlschlag-Handler von HWIOAuth (Facebook/Strava) legt den Fehler nicht
 * in der Sitzung ab; ohne diesen Listener landete man kommentarlos wieder auf
 * /login, etwa wenn über Facebook kein neues Konto mehr entsteht (Fund F37).
 * Interne Fehlertexte bleiben verborgen: nur CustomUserMessageAuthenticationException.
 */
#[AsEventListener(event: LoginFailureEvent::class)]
final class LoginFailureMessageListener
{
    public function __invoke(LoginFailureEvent $event): void
    {
        $exception = $event->getException();

        // Nur fuer Facebook/Strava: andere Wege (Passkey per fetch()) zeigen
        // ihre Fehler selbst, ein Flash stuende dort erst auf der naechsten Seite.
        if (!$event->getAuthenticator() instanceof OAuthAuthenticator
            || !$exception instanceof CustomUserMessageAuthenticationException) {
            return;
        }

        $request = $event->getRequest();

        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $exception->getMessageKey());
        }
    }
}
