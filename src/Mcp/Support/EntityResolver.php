<?php declare(strict_types=1);

namespace App\Mcp\Support;

use App\Entity\SocialNetworkProfile;
use App\Criticalmass\Visibility\ContentVisibility;
use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Location;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\Subride;
use App\Entity\Track;
use App\Entity\Weather;
use App\Mcp\Tool\McpToolException;
use App\Repository\RideRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Löst Städte und Rides aus Slugs/Identifiern auf — gemeinsam genutzt von den
 * MCP-Tools, analog zu den ValueResolvern der API. Wirft {@see McpToolException}
 * mit einer verständlichen Meldung, wenn nichts gefunden wird oder der Inhalt
 * für das aufrufende Konto nicht da ist ({@see ContentVisibility}).
 */
final class EntityResolver
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly RideRepository $rideRepository,
        private readonly ContentVisibility $contentVisibility,
    ) {
    }

    public function city(string $citySlug): City
    {
        $citySlug = trim($citySlug);

        if ('' === $citySlug) {
            throw new McpToolException('citySlug ist erforderlich.');
        }

        $slug = $this->registry->getRepository(CitySlug::class)->findOneBy(['slug' => $citySlug]);
        $city = $slug?->getCity();

        if (null === $city || !$this->contentVisibility->isAccessible($city)) {
            throw new McpToolException(sprintf('Unbekannte Stadt: "%s".', $citySlug));
        }

        return $city;
    }

    /**
     * Löst einen Ride über citySlug + Identifier (Datum YYYY-MM-DD oder Slug) auf.
     */
    public function ride(string $citySlug, string $rideIdentifier): Ride
    {
        $citySlug = trim($citySlug);
        $rideIdentifier = trim($rideIdentifier);

        if ('' === $citySlug || '' === $rideIdentifier) {
            throw new McpToolException('citySlug und rideIdentifier sind erforderlich.');
        }

        try {
            $ride = $this->rideRepository->findByCitySlugAndRideDate($citySlug, $rideIdentifier);
        } catch (\Exception) {
            // rideIdentifier ist kein gültiges Datum → als Slug behandeln.
            $ride = null;
        }

        $ride ??= $this->rideRepository->findOneByCitySlugAndSlug($citySlug, $rideIdentifier);

        if (null === $ride || !$this->contentVisibility->isAccessible($ride)) {
            throw new McpToolException(sprintf('Kein Ride gefunden für "%s/%s".', $citySlug, $rideIdentifier));
        }

        return $ride;
    }

    public function rideEstimate(int $id): RideEstimate
    {
        $estimate = $this->registry->getRepository(RideEstimate::class)->find($id);

        if (null === $estimate || !$this->contentVisibility->isAccessible($estimate)) {
            throw new McpToolException(sprintf('Keine Schätzung mit der ID %d gefunden.', $id));
        }

        return $estimate;
    }

    /**
     * Löst eine Location über citySlug + Location-Slug auf.
     */
    public function location(string $citySlug, string $locationSlug): Location
    {
        $city = $this->city($citySlug);
        $locationSlug = trim($locationSlug);

        if ('' === $locationSlug) {
            throw new McpToolException('locationSlug ist erforderlich.');
        }

        $location = $this->registry->getRepository(Location::class)->findOneBy([
            'city' => $city,
            'slug' => $locationSlug,
        ]);

        if (null === $location || !$this->contentVisibility->isAccessible($location)) {
            throw new McpToolException(sprintf('Keine Location "%s" in Stadt "%s" gefunden.', $locationSlug, $citySlug));
        }

        return $location;
    }

    /**
     * Löst einen Subride über citySlug + rideIdentifier + Subride-ID auf und
     * stellt sicher, dass er zum Ride gehört.
     */
    public function subride(string $citySlug, string $rideIdentifier, int $subrideId): Subride
    {
        $ride = $this->ride($citySlug, $rideIdentifier);
        $subride = $this->registry->getRepository(Subride::class)->find($subrideId);

        if (null === $subride || $subride->getRide()->getId() !== $ride->getId()) {
            throw new McpToolException(sprintf('Kein Subride mit der ID %d für diesen Ride gefunden.', $subrideId));
        }

        return $subride;
    }

    public function post(int $id): Post
    {
        $post = $this->registry->getRepository(Post::class)->find($id);

        if (null === $post || !$this->contentVisibility->isAccessible($post)) {
            throw new McpToolException(sprintf('Kein Forenbeitrag mit der ID %d gefunden.', $id));
        }

        return $post;
    }

    public function track(int $id): Track
    {
        $track = $this->registry->getRepository(Track::class)->find($id);

        if (null === $track || !$this->contentVisibility->isAccessible($track)) {
            throw new McpToolException(sprintf('Kein Track mit der ID %d gefunden.', $id));
        }

        return $track;
    }

    public function photo(int $id): Photo
    {
        $photo = $this->registry->getRepository(Photo::class)->find($id);

        if (null === $photo || !$this->contentVisibility->isAccessible($photo)) {
            throw new McpToolException(sprintf('Kein Foto mit der ID %d gefunden.', $id));
        }

        return $photo;
    }

    public function socialNetworkProfile(int $id): SocialNetworkProfile
    {
        $profile = $this->registry->getRepository(SocialNetworkProfile::class)->find($id);

        if (null === $profile || !$this->contentVisibility->isAccessible($profile)) {
            throw new McpToolException(sprintf('Kein Social-Network-Profil mit der ID %d gefunden.', $id));
        }

        return $profile;
    }

    public function weather(int $id): Weather
    {
        $weather = $this->registry->getRepository(Weather::class)->find($id);

        if (null === $weather || !$this->contentVisibility->isAccessible($weather)) {
            throw new McpToolException(sprintf('Kein Wetter-Eintrag mit der ID %d gefunden.', $id));
        }

        return $weather;
    }
}
