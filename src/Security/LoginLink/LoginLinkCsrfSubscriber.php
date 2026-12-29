<?php declare(strict_types=1);

namespace App\Security\LoginLink;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticator;
use Symfony\Component\Security\Http\Authenticator\LoginLinkAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * Der Anmeldelink wird nur noch über das Formular der Bestätigungsseite
 * eingelöst (login_link.check_post_only). Ohne CSRF-Token könnte eine fremde
 * Seite dieses Formular mit ihrem eigenen, gültigen Link selbst abschicken und
 * den Besucher so in ihr Konto schieben (Login-CSRF).
 *
 * Symfonys LoginLinkAuthenticator kennt kein CSRF-Token. Diese Klasse hängt dem
 * Passport deshalb eine CsrfTokenBadge an; geprüft wird sie vom
 * CsrfProtectionListener (Priorität 512). Beides läuft vor dem Laden des
 * Kontos, ein Link mit falschem Token ist also weder verbraucht noch legt er
 * ein Konto an (AccountCreatingLoginLinkHandler).
 */
final class LoginLinkCsrfSubscriber implements EventSubscriberInterface
{
    public const string TOKEN_ID = 'login_link';
    public const string PARAMETER = '_csrf_token';

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // Nach der Login-Drosselung (2080), vor dem UserProviderListener (1024)
        // und der CSRF-Prüfung (512).
        return [CheckPassportEvent::class => ['addCsrfBadge', 1536]];
    }

    public function addCsrfBadge(CheckPassportEvent $event): void
    {
        $authenticator = $event->getAuthenticator();

        // Mit aktivem Profiler steckt der echte Authenticator in einer Huelle.
        if ($authenticator instanceof TraceableAuthenticator) {
            $authenticator = $authenticator->getAuthenticator();
        }

        if (!$authenticator instanceof LoginLinkAuthenticator) {
            return;
        }

        $passport = $event->getPassport();

        if ($passport->hasBadge(CsrfTokenBadge::class)) {
            return;
        }

        $token = $this->requestStack->getCurrentRequest()?->request->get(self::PARAMETER);

        $passport->addBadge(new CsrfTokenBadge(self::TOKEN_ID, \is_string($token) ? $token : null));
    }
}
