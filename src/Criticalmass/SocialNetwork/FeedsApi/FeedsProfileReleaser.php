<?php declare(strict_types=1);

namespace App\Criticalmass\SocialNetwork\FeedsApi;

use App\Entity\SocialNetworkProfile;
use App\Repository\SocialNetworkProfileRepository;
use Psr\Log\LoggerInterface;

/**
 * Loest ein Profil bei feeds, aber nur, wenn kein anderes aktives Profil hier
 * dieselbe Feeds-ID traegt.
 *
 * feeds gibt bei gleicher Kennung dasselbe Profil zurueck
 * (ClientScopedProfileProcessor::handlePost), und DELETE loest es fuer den ganzen
 * criticalmass-Client. Haben Stadt und Tour dieselbe Instagram-Adresse, haengte
 * das Abschalten oder Umbenennen des einen Profils sonst das andere mit ab — und
 * zwar dauerhaft, weil migrate-to-feeds Profile mit gesetzter Feeds-ID
 * ueberspringt.
 */
class FeedsProfileReleaser
{
    public function __construct(
        private readonly FeedsApiClientInterface $feedsApiClient,
        private readonly SocialNetworkProfileRepository $socialNetworkProfileRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Schaltet ein Profil ab und loest es bei feeds. Gespeichert wird beim Aufrufer.
     *
     * Scheitert das Loesen, bleibt die Feeds-ID stehen, damit
     * criticalmass:social-network:release-from-feeds es nachholen kann.
     */
    public function disable(SocialNetworkProfile $socialNetworkProfile): void
    {
        $feedsProfileId = $socialNetworkProfile->getFeedsProfileId();

        $socialNetworkProfile->setEnabled(false);

        if (null !== $feedsProfileId && $this->release($feedsProfileId, $socialNetworkProfile)) {
            $socialNetworkProfile->setFeedsProfileId(null);
        }
    }

    /**
     * Loest die Feeds-ID $feedsProfileId, die bisher $socialNetworkProfile gehoerte.
     * Die Feeds-ID am Profil selbst setzt der Aufrufer.
     *
     * @return bool false, wenn feeds das Profil noch fuehrt
     */
    public function release(int $feedsProfileId, SocialNetworkProfile $socialNetworkProfile): bool
    {
        $sharedBy = $this->socialNetworkProfileRepository->countOtherEnabledWithFeedsProfileId($feedsProfileId, $socialNetworkProfile);

        if ($sharedBy > 0) {
            $this->logger->info('Feeds profile {feedsId} is still used by {count} other profile(s), not deleting it.', [
                'feedsId' => $feedsProfileId,
                'count' => $sharedBy,
            ]);

            return true;
        }

        try {
            $this->feedsApiClient->deleteProfile($feedsProfileId);
        } catch (\Throwable $exception) {
            $this->logger->error('Failed to delete profile from Feeds API: ' . $exception->getMessage(), ['exception' => $exception]);

            return false;
        }

        return true;
    }
}
