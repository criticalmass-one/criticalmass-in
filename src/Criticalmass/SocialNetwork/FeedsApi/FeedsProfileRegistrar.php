<?php declare(strict_types=1);

namespace App\Criticalmass\SocialNetwork\FeedsApi;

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

        if (!$identifier || !$network) {
            return false;
        }

        $context = [
            'network' => $network,
            'identifier' => $identifier,
            'city' => $profile->getCity()?->getSlug(),
        ];

        try {
            $feedsProfile = $this->feedsApiClient->createProfile($identifier, $network);
        } catch (\Throwable $exception) {
            // Best-effort enrichment, but it must not fail silently: the profile is
            // created locally while the feed is NOT registered at feeds.maltehuebner.dev.
            $this->logger->error('Failed to create profile in Feeds API for {network} "{identifier}" (city {city}): {error}', $context + [
                'error' => $exception->getMessage(),
                'exception' => $exception,
            ]);

            return false;
        }

        $profile->setFeedsProfileId($feedsProfile->getId());

        $this->logger->info('Created Feeds API profile {feedsId} for {network} "{identifier}" (city {city})', $context + [
            'feedsId' => $feedsProfile->getId(),
        ]);

        return true;
    }
}
