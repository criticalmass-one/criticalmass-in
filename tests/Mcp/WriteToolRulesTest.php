<?php declare(strict_types=1);

namespace Tests\Mcp;

use App\Criticalmass\City\CityCreator;
use App\Criticalmass\Visibility\ContentVisibility;
use App\Criticalmass\City\NewCityCheck;
use App\Criticalmass\Forum\ContentWithdrawal;
use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Profile;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsProfileRegistrar;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsProfileReleaser;
use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Criticalmass\SocialNetwork\ProfileWriter;
use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Post;
use App\Entity\Region;
use App\Entity\SocialNetworkProfile;
use App\Entity\User;
use App\Mcp\Support\EntityResolver;
use App\Mcp\Support\McpActor;
use App\Mcp\Tool\CreateCityTool;
use App\Mcp\Tool\CreateSocialProfileTool;
use App\Mcp\Tool\DeletePostTool;
use App\Mcp\Tool\McpToolException;
use App\Repository\RideRepository;
use App\Repository\SocialNetworkProfileRepository;
use App\Serializer\CriticalSerializer;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Validator\Validation;

/**
 * Regeln der Schreib-Werkzeuge ohne Datenbank: was sie ablehnen und was sie
 * dabei nicht mehr anfassen.
 */
final class WriteToolRulesTest extends TestCase
{
    /**
     * @param array<class-string, object> $found je Klasse das Objekt, das jede Suche liefert
     */
    private function registry(array $found, ?ObjectManager $manager = null): ManagerRegistry
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager ?? $this->createStub(ObjectManager::class));
        $registry->method('getRepository')->willReturnCallback(function (string $class) use ($found): ObjectRepository {
            $repository = $this->createStub(ObjectRepository::class);
            $repository->method('find')->willReturn($found[$class] ?? null);
            $repository->method('findOneBy')->willReturn($found[$class] ?? null);

            return $repository;
        });

        return $registry;
    }

    private function resolver(ManagerRegistry $registry): EntityResolver
    {
        $contentVisibility = $this->createStub(ContentVisibility::class);
        $contentVisibility->method('isAccessible')->willReturn(true);

        return new EntityResolver($registry, $this->createStub(RideRepository::class), $contentVisibility);
    }

    private function actor(User $user): McpActor
    {
        $actor = $this->createStub(McpActor::class);
        $actor->method('user')->willReturn($user);

        return $actor;
    }

    private function untouchedManager(): ObjectManager
    {
        $manager = $this->createMock(ObjectManager::class);
        $manager->expects(self::never())->method('persist');
        $manager->expects(self::never())->method('remove');
        $manager->expects(self::never())->method('flush');

        return $manager;
    }

    public function testAPostIsOnlyWithdrawnIfTheVoterAgrees(): void
    {
        $post = new Post();
        $security = $this->createMock(Security::class);
        $security->expects(self::once())->method('isGranted')->with('delete', $post)->willReturn(false);
        $withdrawal = $this->createMock(ContentWithdrawal::class);
        $withdrawal->expects(self::never())->method('withdrawPost');
        $registry = $this->registry([Post::class => $post], $this->untouchedManager());

        $this->expectException(McpToolException::class);
        (new DeletePostTool($this->resolver($registry), $registry, $withdrawal, $security))->call(['postId' => 5]);
    }

    public function testAWithdrawnPostIsNotRemoved(): void
    {
        $post = new Post();
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturn(true);
        $withdrawal = $this->createMock(ContentWithdrawal::class);
        $withdrawal->expects(self::once())->method('withdrawPost')->with($post);
        $manager = $this->createMock(ObjectManager::class);
        $manager->expects(self::never())->method('remove');
        $manager->expects(self::once())->method('flush');
        $registry = $this->registry([Post::class => $post], $manager);

        (new DeletePostTool($this->resolver($registry), $registry, $withdrawal, $security))->call(['postId' => 5]);
    }

    /**
     * @return iterable<string, array{list<string>, bool, string}>
     */
    public static function rejectedCities(): iterable
    {
        yield 'gewuenschter Slug vergeben' => [['neue-stadt'], true, '"neue-stadt" existiert bereits'];
        yield 'erzeugter Slug vergeben' => [['hamburg'], true, '"hamburg" existiert bereits'];
        yield 'keine Region' => [[], false, 'region'];
    }

    /**
     * @param list<string> $taken
     */
    #[DataProvider('rejectedCities')]
    public function testNewCityIsRejected(array $taken, bool $regionFound, string $message): void
    {
        $this->expectException(McpToolException::class);
        $this->expectExceptionMessage($message);

        $this->createCityTool($taken, $regionFound, $this->untouchedManager())->call([
            'citySlug' => 'neue-stadt',
            'region' => 'hamburg',
            'city' => ['city' => 'Hamburg', 'timezone' => 'Europe/Berlin'],
        ]);
    }

    public function testAnUnreadableFieldIsNamedWithoutInternals(): void
    {
        try {
            $this->createCityTool([], true, $this->untouchedManager())->call([
                'citySlug' => 'neue-stadt',
                'region' => 'hamburg',
                'city' => ['city' => 'Hamburg', 'timezone' => 'Europe/Berlin', 'latitude' => ['nord']],
            ]);
            self::fail('Der Wert ist unbrauchbar.');
        } catch (McpToolException $exception) {
            self::assertSame('Daten konnten nicht gelesen werden: Das Feld "latitude" hat einen ungültigen Wert.', $exception->getMessage());
        }
    }

    public function testNewCityWithoutNameIsRejected(): void
    {
        $this->expectException(McpToolException::class);
        $this->expectExceptionMessage('Validierung fehlgeschlagen');

        $this->createCityTool([], true, $this->untouchedManager())->call(['citySlug' => 'neue-stadt', 'region' => 'hamburg', 'city' => ['timezone' => 'Europe/Berlin']]);
    }

    public function testNewCityCarriesRegionAndAccount(): void
    {
        $city = null;
        $manager = $this->createStub(ObjectManager::class);
        $manager->method('persist')->willReturnCallback(static function (object $entity) use (&$city): void {
            $city = $entity instanceof City ? $entity : $city;
        });

        $user = new User();
        $this->createCityTool([], true, $manager, $user)->call([
            'citySlug' => 'neue-stadt',
            'region' => 'hamburg',
            'city' => ['city' => 'Hamburg', 'timezone' => 'Europe/Berlin'],
        ]);

        self::assertInstanceOf(City::class, $city);
        self::assertSame($user, $city->getUser());
        self::assertNotNull($city->getRegion());
    }

    /**
     * @param list<string> $taken
     */
    private function createCityTool(array $taken, bool $regionFound, ObjectManager $manager, User $user = new User()): CreateCityTool
    {
        $check = $this->createStub(NewCityCheck::class);
        $check->method('findRegion')->willReturn($regionFound ? new Region() : null);
        $check->method('findTakenSlug')->willReturnCallback(
            static fn (string ...$slugs): ?string => array_values(array_intersect($slugs, $taken))[0] ?? null,
        );

        $registry = $this->registry([], $manager);

        return new CreateCityTool(
            $registry,
            new CriticalSerializer(),
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            $this->actor($user),
            $check,
            new CityCreator($registry, $check),
        );
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function rejectedProfiles(): iterable
    {
        yield 'unbekanntes Netzwerk' => [['network' => 'erfunden', 'identifier' => 'cm_hamburg'], 'Netzwerk'];
        yield 'interne Adresse' => [['network' => 'homepage', 'identifier' => 'http://intern.local/'], 'vollständige Adresse'];
        yield 'ohne Kennung' => [['network' => 'homepage'], 'Validierung fehlgeschlagen'];
    }

    /**
     * @param array<string, string> $profile
     */
    #[DataProvider('rejectedProfiles')]
    public function testNewSocialProfileIsRejected(array $profile, string $message): void
    {
        $feeds = $this->createMock(FeedsApiClientInterface::class);
        $feeds->expects(self::never())->method('createProfile');

        $this->expectException(McpToolException::class);
        $this->expectExceptionMessage($message);

        $this->createProfileTool($feeds, $this->untouchedManager())->call(['citySlug' => 'hamburg', 'profile' => $profile]);
    }

    public function testNewSocialProfileIsRegisteredAtFeeds(): void
    {
        $feeds = $this->createMock(FeedsApiClientInterface::class);
        $feeds->expects(self::once())->method('createProfile')->with('https://example.org', 'homepage')
            ->willReturn(Profile::fromApiResponse(['id' => 9001, 'identifier' => 'https://example.org']));

        $profile = null;
        $manager = $this->createMock(ObjectManager::class);
        $manager->expects(self::once())->method('persist')->willReturnCallback(static function (object $entity) use (&$profile): void {
            $profile = $entity;
        });
        $manager->expects(self::exactly(2))->method('flush');

        $user = new User();
        $response = $this->createProfileTool($feeds, $manager, $user)->call([
            'citySlug' => 'hamburg',
            'profile' => ['network' => 'homepage', 'identifier' => 'https://example.org'],
        ]);

        self::assertSame('ok', json_decode($response, true, flags: JSON_THROW_ON_ERROR)['feeds_sync']);

        self::assertInstanceOf(SocialNetworkProfile::class, $profile);
        self::assertSame(9001, $profile->getFeedsProfileId());
        self::assertSame($user, $profile->getCreatedBy());
    }

    public function testNewSocialProfileReportsAFailedRegistration(): void
    {
        $feeds = $this->createStub(FeedsApiClientInterface::class);
        $feeds->method('createProfile')->willThrowException(new \RuntimeException('down'));

        $response = json_decode($this->createProfileTool($feeds, $this->createStub(ObjectManager::class))->call([
            'citySlug' => 'hamburg',
            'profile' => ['network' => 'homepage', 'identifier' => 'https://example.org'],
        ]), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('failed', $response['feeds_sync']);
        self::assertSame('https://example.org', $response['identifier']);
    }

    private function limiter(int $limit): RateLimiterFactory
    {
        return new RateLimiterFactory(['id' => 'test', 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 day'], new InMemoryStorage());
    }

    public function testNewSocialProfilesAreLimitedPerAccount(): void
    {
        $feeds = $this->createStub(FeedsApiClientInterface::class);
        $feeds->method('createProfile')->willReturn(Profile::fromApiResponse(['id' => 9001, 'identifier' => 'x']));
        $tool = $this->createProfileTool($feeds, $this->createStub(ObjectManager::class));
        $arguments = ['citySlug' => 'hamburg', 'profile' => ['network' => 'homepage', 'identifier' => 'https://example.org']];

        for ($i = 0; $i < 10; ++$i) {
            $tool->call($arguments);
        }

        $this->expectException(McpToolException::class);
        $this->expectExceptionMessage('Morgen');
        $tool->call($arguments);
    }

    private function createProfileTool(FeedsApiClientInterface $feeds, ObjectManager $manager, User $user = new User()): CreateSocialProfileTool
    {
        $slug = new CitySlug('hamburg');
        $slug->setCity((new City())->setMainSlug($slug));
        $registry = $this->registry([CitySlug::class => $slug], $manager);

        $networkManager = $this->createStub(NetworkManagerInterface::class);
        $networkManager->method('hasNetwork')->willReturnCallback(static fn (string $network): bool => 'homepage' === $network);

        return new CreateSocialProfileTool(
            $registry,
            new CriticalSerializer(),
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            $this->actor($user),
            $this->resolver($registry),
            $networkManager,
            new ProfileWriter(
                $registry,
                new FeedsProfileRegistrar($feeds, new NullLogger()),
                new FeedsProfileReleaser($feeds, $this->createStub(SocialNetworkProfileRepository::class), new NullLogger()),
                new LockFactory(new InMemoryStore()),
                $this->limiter(10),
                $this->limiter(30),
            ),
        );
    }
}
