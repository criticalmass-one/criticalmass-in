<?php declare(strict_types=1);

namespace App\Criticalmass\SocialNetwork\FeedsApi;

use App\Criticalmass\SocialNetwork\FeedsApi\Dto\FeedItem;
use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Network;
use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Profile;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class FeedsApiClient implements FeedsApiClientInterface
{
    /**
     * Ohne eigene Grenze wartete eine Anfrage bis zum default_socket_timeout
     * (60 s), und jede Seitenansicht mit Beitraegen hielt so lange einen
     * FPM-Prozess fest (Fund G13). Lesende Abrufe stecken in Seitenaufrufen
     * und bekommen deshalb eine kurze Gesamtdauer; Schreibende (Profile
     * anlegen, laeuft in Befehlen) nur die Wartegrenze. Befehle wie das
     * Vorwaermen des Caches duerfen laenger lesen.
     */
    public const float IDLE_TIMEOUT = 10.0;
    public const float WEB_READ_MAX_DURATION = 5.0;
    public const float CLI_READ_MAX_DURATION = 60.0;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $feedsApiUrl,
        private readonly string $feedsApiToken,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** @return Network[] */
    public function getNetworks(): array
    {
        $data = $this->request('GET', '/api/networks');

        return array_map(
            fn(array $item) => Network::fromApiResponse($item),
            $data['member'] ?? $data
        );
    }

    public function createProfile(string $identifier, string $networkIdentifier): Profile
    {
        $networks = $this->getNetworks();
        $networkIri = null;

        foreach ($networks as $network) {
            if ($network->getIdentifier() === $networkIdentifier) {
                $networkIri = $network->getIri();
                break;
            }
        }

        if (!$networkIri) {
            throw new \RuntimeException(sprintf('Network "%s" not found in Feeds API', $networkIdentifier));
        }

        $data = $this->request('POST', '/api/profiles', [
            'identifier' => $identifier,
            'network' => $networkIri,
            'autoFetch' => true,
        ]);

        // Ohne gueltige Kennung hat feeds nichts angelegt, auch wenn der Status stimmt (#1452).
        if (!\is_int($data['id'] ?? null) || $data['id'] < 1) {
            throw new \RuntimeException('Feeds API returned no profile id for POST /api/profiles');
        }

        return Profile::fromApiResponse($data);
    }

    public function deleteProfile(int $feedsProfileId): void
    {
        try {
            $this->request('DELETE', sprintf('/api/profiles/%d', $feedsProfileId));
        } catch (\RuntimeException $exception) {
            // Schon geloest, etwa von einem frueheren Versuch.
            if (404 !== $exception->getCode()) {
                throw $exception;
            }
        }
    }

    public function getProfile(int $feedsProfileId): ?Profile
    {
        try {
            $data = $this->request('GET', sprintf('/api/profiles/%d', $feedsProfileId));

            return Profile::fromApiResponse($data);
        } catch (\Exception) {
            return null;
        }
    }

    /** @return Profile[] */
    public function getProfiles(?string $networkIdentifier = null): array
    {
        $query = [];

        if ($networkIdentifier) {
            $query['network'] = $networkIdentifier;
        }

        $data = $this->request('GET', '/api/profiles', queryParams: $query);

        return array_map(
            fn(array $item) => Profile::fromApiResponse($item),
            $data['member'] ?? $data
        );
    }

    /**
     * @param int[]|null $profileIds
     * @return FeedItem[]
     */
    public function getTimelineItems(
        ?int $limit = null,
        ?\DateTimeInterface $since = null,
        ?\DateTimeInterface $until = null,
        ?string $networkIdentifier = null,
        ?array $profileIds = null,
        string $orderDirection = 'desc',
    ): array {
        $query = [];

        if ($limit) {
            $query['limit'] = $limit;
        }

        if ($since) {
            $query['since'] = $since->format(\DateTimeInterface::ATOM);
        }

        if ($until) {
            $query['until'] = $until->format(\DateTimeInterface::ATOM);
        }

        if ($networkIdentifier) {
            $query['network'] = $networkIdentifier;
        }

        if ($profileIds) {
            $query['profile'] = $profileIds;
        }

        $query['order[dateTime]'] = $orderDirection;

        $data = $this->request('GET', '/api/timeline', queryParams: $query);

        return $this->feedItems($data['member'] ?? $data);
    }

    /** @return FeedItem[] */
    /** @param list<int>|null $profileIds */
    public function getItems(
        ?array $profileIds = null,
        int $page = 1,
        string $orderDirection = 'desc',
        ?\DateTimeInterface $since = null,
    ): array {
        $query = [
            'page' => $page,
            'order[dateTime]' => $orderDirection,
        ];

        if ($profileIds) {
            $query['profile'] = $profileIds;
        }

        if ($since) {
            $query['dateTime[after]'] = $since->format(\DateTimeInterface::ATOM);
        }

        $data = $this->request('GET', '/api/items', queryParams: $query);

        return $this->feedItems($data['member'] ?? $data);
    }

    /**
     * Ein unlesbarer Eintrag faellt allein weg.
     *
     * @return list<FeedItem>
     */
    private function feedItems(mixed $data): array
    {
        if (!is_array($data)) {
            throw new \RuntimeException('Feeds API returned no list of items');
        }

        $items = [];
        $skipped = 0;

        foreach ($data as $item) {
            try {
                $items[] = FeedItem::fromApiResponse($item);
            } catch (\Throwable) {
                ++$skipped;
            }
        }

        if ($skipped > 0) {
            $this->logger->warning('Unreadable feed items skipped', ['count' => $skipped]);
        }

        return $items;
    }

    private function request(string $method, string $path, ?array $body = null, array $queryParams = []): ?array
    {
        $options = [
            'timeout' => self::IDLE_TIMEOUT,
            'headers' => [
                'Authorization' => sprintf('Bearer %s', $this->feedsApiToken),
                'Accept' => 'application/ld+json',
                'Content-Type' => 'application/json',
            ],
        ];

        if ($body !== null) {
            $options['json'] = $body;
        }

        if ('GET' === $method) {
            $options['max_duration'] = 'cli' === \PHP_SAPI ? self::CLI_READ_MAX_DURATION : self::WEB_READ_MAX_DURATION;
        }

        $url = rtrim($this->feedsApiUrl, '/') . $path;

        if ($queryParams) {
            $url .= '?' . http_build_query($queryParams);
        }

        $response = $this->httpClient->request($method, $url, $options);
        $statusCode = $response->getStatusCode();

        if ($statusCode === 204) {
            return null;
        }

        if ($statusCode >= 400) {
            throw new \RuntimeException(sprintf('Feeds API returned status %d for %s %s', $statusCode, $method, $path), $statusCode);
        }

        return $response->toArray();
    }
}
