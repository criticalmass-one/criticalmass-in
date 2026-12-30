<?php declare(strict_types=1);

namespace App\Security\RememberMe;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;
use Symfony\Component\Security\Http\RememberMe\ResponseListener;

/**
 * Nimmt kein Remember-me-Cookie mehr an, dessen Anmeldung durch Abmelden
 * beendet wurde ({@see RememberMeFamilies}). Eine neue Anmeldung im selben Browser
 * beendet die vorige ebenso, denn das alte Cookie ersetzt Symfony nur dort.
 *
 * Eine Sitzung, die ueber ein Cookie entstanden ist, merkt sich dessen Familie und
 * endet mit ihr, auch auf einem anderen Geraet.
 */
#[AsDecorator('security.authenticator.remember_me_handler.main')]
final readonly class RevocableRememberMeHandler implements RememberMeHandlerInterface
{
    private const string COOKIE = 'REMEMBERME';
    private const string SESSION_FAMILY = '_remember_me_family';

    public function __construct(
        private RememberMeHandlerInterface $inner,
        private RememberMeFamilies $families,
        private RequestStack $requestStack,
    ) {
    }

    public function createRememberMeCookie(UserInterface $user): void
    {
        $this->inner->createRememberMeCookie($user);
    }

    public function consumeRememberMeCookie(RememberMeDetails $rememberMeDetails): UserInterface
    {
        $used = $rememberMeDetails->toString();

        if ($this->families->isRevoked($used)) {
            throw new AuthenticationException('The cookie has been revoked.');
        }

        $user = $this->inner->consumeRememberMeCookie($rememberMeDetails);
        $request = $this->requestStack->getMainRequest();

        if (null !== $request && $request->hasSession()) {
            $request->getSession()->set(self::SESSION_FAMILY, $this->families->familyOf($used));
        }

        $renewed = $request?->attributes->get(ResponseListener::COOKIE_ATTR_NAME);

        if ($renewed instanceof Cookie && '' !== (string) $renewed->getValue()) {
            $this->families->link($used, (string) $renewed->getValue());
        }

        return $user;
    }

    public function clearRememberMeCookie(): void
    {
        $this->inner->clearRememberMeCookie();
    }

    /**
     * Nur bei Anmeldungen, die das Cookie im Browser ersetzen oder loeschen
     * (RememberMeListener). Die Anmeldung ueber das Cookie selbst traegt die Marke
     * nicht, sonst beendete jede Erneuerung ihre eigene Familie.
     */
    #[AsEventListener]
    public function onLogin(LoginSuccessEvent $event): void
    {
        if ($event->getPassport()->hasBadge(RememberMeBadge::class)) {
            $this->revokeSentCookie($event->getRequest(), $event->getUser());

            // Die Sitzung gehoert jetzt zur neuen Anmeldung.
            if ($event->getRequest()->hasSession()) {
                $event->getRequest()->getSession()->remove(self::SESSION_FAMILY);
            }
        }
    }

    /**
     * Bei jedem Aufruf einer angemeldeten Sitzung.
     */
    #[AsEventListener]
    public function onSessionRefresh(CheckRefreshedUserEvent $event): void
    {
        $request = $this->requestStack->getMainRequest();
        $family = null !== $request && $request->hasSession() ? $request->getSession()->get(self::SESSION_FAMILY) : null;

        if (\is_string($family) && $this->families->isFamilyRevoked($family)) {
            $event->setUserChanged(true, new AuthenticationException('The login of this session has been revoked.'));
        }
    }

    #[AsEventListener]
    public function onLogout(LogoutEvent $event): void
    {
        $this->revokeSentCookie($event->getRequest(), $event->getToken()?->getUser());
    }

    private function revokeSentCookie(Request $request, ?UserInterface $user): void
    {
        $cookie = $request->cookies->get(self::COOKIE);

        if (!$user instanceof User || !\is_string($cookie)) {
            return;
        }

        try {
            $details = RememberMeDetails::fromRawCookie($cookie);
        } catch (AuthenticationException) {
            return;
        }

        // Fremde oder erfundene Cookies hinterlassen nichts im Speicher.
        if ($details->getUserIdentifier() === $user->getUserIdentifier()) {
            $this->families->revoke($details->toString());
        }
    }
}
