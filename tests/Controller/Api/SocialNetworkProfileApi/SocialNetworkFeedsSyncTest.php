<?php declare(strict_types=1);

namespace Tests\Controller\Api\SocialNetworkProfileApi;

use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Profile;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use Doctrine\DBAL\Connection;
use Tests\Controller\Api\AbstractApiControllerTestCase;

/** Die Antwort auf ein neues Profil sagt, ob es auch bei feeds angekommen ist (#1452). */
final class SocialNetworkFeedsSyncTest extends AbstractApiControllerTestCase
{
    /** Die Felder, die es vor `feeds_sync` gab (leere laesst der Serializer weg). */
    private const array FIELDS = ['id', 'identifier', 'network', 'created_at', 'auto_publish', 'auto_fetch', 'additional_data', 'city_id', 'safe_url'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
        $this->actAsOwnService();
        $this->connection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection()->rollBack();

        parent::tearDown();
    }

    public function testASuccessfulSyncIsReported(): void
    {
        $feeds = $this->createStub(FeedsApiClientInterface::class);
        $feeds->method('createProfile')->willReturn(Profile::fromApiResponse(['id' => 777002, 'identifier' => 'x']));

        $profile = $this->create($feeds);

        self::assertSame('ok', $profile['feeds_sync']);
        self::assertSame(777002, $profile['feeds_profile_id']);
    }

    public function testAFailedSyncIsReportedAndTheProfileIsKept(): void
    {
        $feeds = $this->createStub(FeedsApiClientInterface::class);
        $feeds->method('createProfile')->willThrowException(new \RuntimeException('down'));

        $profile = $this->create($feeds);

        self::assertSame('failed', $profile['feeds_sync']);
        self::assertArrayNotHasKey('feeds_profile_id', $profile);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM social_network_profile WHERE id = :id', ['id' => $profile['id']]));
    }

    /** @return array<string, mixed> */
    private function create(FeedsApiClientInterface $feeds): array
    {
        static::getContainer()->set(FeedsApiClientInterface::class, $feeds);

        $this->client->request('PUT', '/api/hamburg/socialnetwork-profiles', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'network' => 'homepage',
            'identifier' => 'https://example.org/feeds-sync',
        ], JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
        $profile = $this->getJsonResponse();
        self::assertEqualsCanonicalizing([...self::FIELDS, 'feeds_sync'], array_values(array_diff(array_keys($profile), ['feeds_profile_id'])));
        self::assertResponseHeaderSame('X-Feeds-Sync', $profile['feeds_sync']);

        return $profile;
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
