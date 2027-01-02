<?php declare(strict_types=1);

namespace App\Criticalmass\SocialNetwork\FeedsApi;

use App\Criticalmass\SocialNetwork\IdentifierPolicy;
use App\Entity\SocialNetworkProfile;
use Psr\Log\LoggerInterface;

/**
 * Meldet ein neues Profil bei feeds an und merkt sich dessen Feeds-ID.
 * Gespeichert wird beim Aufrufer.
 */
class FeedsProfileRegistrar
{
    public function __construct(
        private readonly FeedsApiClientInterface $feedsApiClient,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return bool false, wenn das Profil nicht angemeldet ist; ein Fehler steht im Log.
     */
    public function register(SocialNetworkProfile $profile): bool
    {
        $identifier = $profile->getIdentifier();
        $network = $profile->getNetwork();

        // Die Kennung kann ein Klarname sein und bleibt deshalb aus dem Log; die Profil-ID genuegt.
        $context = [
            'profileId' => $profile->getId(),
            'network' => $network,
            'city' => $profile->getCity()?->getSlug(),
        ];

        if (!$identifier || !$network) {
            $this->logger->error('Social network profile {profileId} (city {city}) is not registered at feeds: identifier or network is missing.', $context);

            return false;
        }

        if (!IdentifierPolicy::isAcceptable($identifier, $network)) {
            $this->logger->warning('Social network profile {profileId} ({network}, city {city}) is not registered at feeds: no acceptable public address.', $context);

            return false;
        }

        try {
            $feedsProfile = $this->feedsApiClient->createProfile($identifier, $network);
        } catch (\Throwable $exception) {
            // Best-effort enrichment, but it must not fail silently: the profile is
            // created locally while the feed is NOT registered at feeds.maltehuebner.dev.
            $this->logger->error('Social network profile {profileId} ({network}, city {city}) is not registered at feeds: {error} Run criticalmass:social-network:migrate-to-feeds to retry.', $context + [
                'error' => $exception->getMessage(),
                'exception' => $exception,
            ]);

            return false;
        }

        $profile->setFeedsProfileId($feedsProfile->getId());

        $this->logger->info('Registered social network profile {profileId} ({network}, city {city}) at feeds as {feedsId}', $context + [
            'feedsId' => $feedsProfile->getId(),
        ]);

        return true;
    }
}
