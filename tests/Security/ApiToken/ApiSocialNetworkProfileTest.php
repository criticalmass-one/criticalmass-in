<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Profile;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Entity\SocialNetworkProfile;
use App\Security\ApiToken\ApiScope;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Lock\LockFactory;

/** Fuer Social-Media-Profile gelten ueber die API dieselben Regeln wie auf der Webseite. */
final class ApiSocialNetworkProfileTest extends AbstractApiTokenTestCase
{
    private const string LIST = '/api/hamburg/socialnetwork-profiles';

    /** @var list<string> */
    private array $feedsCalls = [];

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $networks = $this->createStub(NetworkManagerInterface::class);
        $networks->method('hasNetwork')->willReturn(true);
        static::getContainer()->set(NetworkManagerInterface::class, $networks);

        $feeds = $this->createStub(FeedsApiClientInterface::class);
        $feeds->method('createProfile')->willReturnCallback(function (string $identifier): Profile {
            $this->feedsCalls[] = 'create:' . $identifier;

            return Profile::fromApiResponse(['id' => 778001, 'identifier' => $identifier]);
        });
        $feeds->method('deleteProfile')->willReturnCallback(function (int $id): void {
            $this->feedsCalls[] = 'delete:' . $id;
        });
        static::getContainer()->set(FeedsApiClientInterface::class, $feeds);

        $this->resetLimiters();
        [, $this->token] = $this->createApiToken([ApiScope::SocialNetworkWrite], [ApiScope::SocialNetworkWrite]);
    }

    protected function tearDown(): void
    {
        $this->resetLimiters();

        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function unacceptableAddresses(): iterable
    {
        yield 'interner Name' => ['http://nas.local/'];
        yield 'IP-Adresse' => ['http://10.0.0.1/'];
        yield 'nur Handle' => ['@criticalmass'];
    }

    #[DataProvider('unacceptableAddresses')]
    public function testUnacceptableAddressIsRejected(string $identifier): void
    {
        $profile = $this->profile();
        $payload = ['network' => 'homepage', 'identifier' => $identifier];

        self::assertSame(400, $this->api('PUT', self::LIST, $this->token, $payload));
        self::assertSame(400, $this->api('POST', self::LIST . '/' . $profile->getId(), $this->token, $payload));

        self::assertSame([], $this->feedsCalls);
        self::assertSame('https://twitter.com/criticalmassHH', $this->profile()->getIdentifier());
        self::assertNull($this->em()->getRepository(SocialNetworkProfile::class)->findOneBy(['identifier' => $identifier]));
    }

    public function testChangedAddressIsRegisteredAndTheOldOneReleased(): void
    {
        $id = $this->profile()->getId();

        self::assertSame(200, $this->api('POST', self::LIST . '/' . $id, $this->token, ['identifier' => 'https://twitter.com/neu']));

        $this->em()->clear();
        self::assertSame(778001, $this->em()->find(SocialNetworkProfile::class, $id)?->getFeedsProfileId());
        self::assertSame(['create:https://twitter.com/neu', 'delete:9001'], $this->feedsCalls);
    }

    public function testUnchangedAddressStaysRegistered(): void
    {
        self::assertSame(200, $this->api('POST', self::LIST . '/' . $this->profile()->getId(), $this->token, ['auto_publish' => false]));

        self::assertSame([], $this->feedsCalls);
        self::assertFalse($this->profile()->isAutoPublish());
    }

    public function testNewProfilesAreLimitedPerAccount(): void
    {
        $this->exhaust('limiter.socialnetwork_add');

        self::assertSame(429, $this->api('PUT', self::LIST, $this->token, ['network' => 'homepage', 'identifier' => 'https://example.org/viele']));
        self::assertSame([], $this->feedsCalls);
    }

    public function testChangesAreLimitedPerAccount(): void
    {
        $path = self::LIST . '/' . $this->profile()->getId();
        $this->exhaust('limiter.socialnetwork_change');

        self::assertSame(429, $this->api('POST', $path, $this->token, ['identifier' => 'https://twitter.com/neu']));
        self::assertSame(429, $this->api('DELETE', $path, $this->token));
        self::assertSame([], $this->feedsCalls);
        self::assertTrue($this->profile()->isEnabled());
    }

    public function testAParallelChangeIsReported(): void
    {
        $id = $this->profile()->getId();
        $lock = static::getContainer()->get(LockFactory::class)->createLock('socialnetwork_profile_' . $id, 30.0);
        self::assertTrue($lock->acquire());

        try {
            self::assertSame(409, $this->api('POST', self::LIST . '/' . $id, $this->token, ['identifier' => 'https://twitter.com/neu']));
        } finally {
            $lock->release();
        }

        self::assertSame([], $this->feedsCalls);
    }

    private function profile(): SocialNetworkProfile
    {
        $this->em()->clear();
        $profile = $this->em()->getRepository(SocialNetworkProfile::class)->findOneBy(['identifier' => 'https://twitter.com/criticalmassHH']);
        self::assertInstanceOf(SocialNetworkProfile::class, $profile);
        $profile->setFeedsProfileId(9001);
        $this->em()->flush();

        return $profile;
    }

    private function exhaust(string $id): void
    {
        $limiter = static::getContainer()->get($id)->create('user-' . $this->user(self::USER)->getId());

        while ($limiter->consume()->isAccepted()) {
        }
    }

    private function resetLimiters(): void
    {
        foreach (['limiter.socialnetwork_add', 'limiter.socialnetwork_change'] as $id) {
            static::getContainer()->get($id)->create('user-' . $this->user(self::USER)->getId())->reset();
        }
    }
}
