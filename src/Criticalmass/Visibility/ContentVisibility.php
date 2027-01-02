<?php declare(strict_types=1);

namespace App\Criticalmass\Visibility;

use App\Criticalmass\City\CityVisibility;
use App\Entity\City;
use App\Entity\Participation;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\RideEstimate;
use App\Entity\Track;
use App\Entity\User;
use App\Repository\BlockedCityRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Wer einen Inhalt erreicht, dessen Stadt oder Forum abgeschaltet (ContentPlace)
 * oder dessen Stadt gesperrt ist (city_blocked): die Administration, die eigenen
 * Dienste und bei persoenlichen Inhalten das Konto, dem sie gehoeren. Fuer alle
 * anderen gibt es ihn nicht.
 *
 * ContentVisibilityListener wendet das auf die Argumente jeder Controller-Aktion
 * an, EntityResolver auf die MCP-Werkzeuge. Selbst aufrufen muss es nur, wer
 * einen Inhalt erst in der Aktion laedt.
 */
class ContentVisibility
{
    public function __construct(
        private readonly CityVisibility $cityVisibility,
        private readonly BlockedCityRepository $blockedCityRepository,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    /**
     * @param bool $respectBlock false nur fuer die Seiten, die den Sperrhinweis selbst zeigen
     */
    public function isAccessible(object $content, bool $respectBlock = true): bool
    {
        if (ContentPlace::isOpen($content) && !($respectBlock && $this->isBlocked($content))) {
            return true;
        }

        return $this->cityVisibility->isPrivileged() || $this->isOwn($content);
    }

    /**
     * @throws NotFoundHttpException
     */
    public function denyUnlessAccessible(object $content, bool $respectBlock = true): void
    {
        if (!$this->isAccessible($content, $respectBlock)) {
            throw new NotFoundHttpException('Not found');
        }
    }

    private function isBlocked(object $content): bool
    {
        foreach (ContentPlace::placesOf($content) as $place) {
            if ($place instanceof City && null !== $place->getId() && null !== $this->blockedCityRepository->findCurrentCityBlock($place)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Staedte, Touren, Mini-Masses, Zyklen und Profile gehoeren niemandem
     * (Wiki-Prinzip), auch nicht dem Konto, das sie angelegt hat.
     */
    private function isOwn(object $content): bool
    {
        if (!$content instanceof Photo
            && !$content instanceof Track
            && !$content instanceof Post
            && !$content instanceof Participation
            && !$content instanceof RideEstimate
        ) {
            return false;
        }

        $user = $this->tokenStorage->getToken()?->getUser();

        return $user instanceof User && null !== $user->getId() && $content->getUser()?->getId() === $user->getId();
    }
}
