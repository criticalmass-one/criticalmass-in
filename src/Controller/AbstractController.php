<?php declare(strict_types=1);

namespace App\Controller;

use App\Criticalmass\Flash\LinkFlashMessage;
use App\Entity\Track;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController as AbstractFrameworkController;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

abstract class AbstractController extends AbstractFrameworkController
{
    public function __construct(
        protected readonly ManagerRegistry $managerRegistry
    )
    {

    }

    /**
     * Zieht einen Token je angemeldetem Nutzer ab; ist der Eimer leer, gibt es eine 429.
     *
     * @throws TooManyRequestsHttpException
     */
    protected function throttle(RateLimiterFactoryInterface $limiter): void
    {
        $user = $this->getUser();
        $key = $user instanceof User ? 'user-' . $user->getId() : 'user-' . $user?->getUserIdentifier();
        $limit = $limiter->create($key)->consume();

        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Zu viele Änderungen in kurzer Zeit. Bitte warte einen Moment.');
        }
    }

    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            'translator' => '?' . TranslatorInterface::class,
        ]);
    }

    /**
     * Flash-Meldung mit Link. Text und Linktext sind Übersetzungsschlüssel. Gespeichert wird
     * ein Stringable-Objekt statt eines Arrays, damit auch Rahmen, die nur {{ message }}
     * ausgeben, lesbaren Text zeigen; Flash/_message.html.twig setzt den Link.
     */
    protected function addLinkFlash(string $type, string $text, string $url, string $linkText): void
    {
        $translator = $this->container->get('translator');

        $this->addFlash($type, new LinkFlashMessage($translator->trans($text), $url, $translator->trans($linkText)));
    }

    /**
     * Fund F15: Ein hochgeladener Track ist sofort öffentlich, auch ein Start oder Ende
     * an der Haustür. Ohne Track (mehrere übernommen) führt der Link zur eigenen Trackliste.
     */
    protected function addTrackPrivacyFlash(?Track $track = null): void
    {
        if (null === $track) {
            $this->addLinkFlash('info', 'track_privacy.flash_list', $this->generateUrl('caldera_criticalmass_track_list'), 'track_privacy.flash_list_link');

            return;
        }

        $this->addLinkFlash('info', 'track_privacy.flash', $this->generateUrl('caldera_criticalmass_track_range', ['id' => $track->getId()]), 'track_privacy.flash_link');
    }
}
