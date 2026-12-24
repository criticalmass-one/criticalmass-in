<?php declare(strict_types=1);

namespace App\Security\RememberMe;

use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Component\Security\Http\RememberMe\RememberMeHandlerInterface;
use Symfony\Component\Security\Http\RememberMe\ResponseListener;

/**
 * Nimmt kein Remember-me-Cookie mehr an, dessen Anmeldung durch Abmelden
 * beendet wurde ({@see RememberMeFamilies}).
 */
#[AsDecorator('security.authenticator.remember_me_handler.main')]
final readonly class RevocableRememberMeHandler implements RememberMeHandlerInterface
{
    private const string COOKIE = 'REMEMBERME';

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
        $renewed = $this->requestStack->getMainRequest()?->attributes->get(ResponseListener::COOKIE_ATTR_NAME);

        if ($renewed instanceof Cookie && '' !== (string) $renewed->getValue()) {
            $this->families->link($used, (string) $renewed->getValue());
        }

        return $user;
    }

    public function clearRememberMeCookie(): void
    {
        $this->inner->clearRememberMeCookie();
    }

    #[AsEventListener]
    public function onLogout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        $cookie = $event->getRequest()->cookies->get(self::COOKIE);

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
