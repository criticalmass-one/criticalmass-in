<?php declare(strict_types=1);

namespace Tests\SocialNetwork\FeedsApi;

use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Profile;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsApiClientInterface;
use App\Criticalmass\SocialNetwork\FeedsApi\FeedsProfileRegistrar;
use App\Entity\SocialNetworkProfile;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/** Ein gescheiterter Abgleich steht als Fehler im Log, aber ohne die Kennung (#1452). */
final class FeedsProfileRegistrarTest extends TestCase
{
    private const string IDENTIFIER = 'https://example.org/erika.mustermann';

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $records = [];

    public function testAFailureIsLoggedWithoutTheIdentifier(): void
    {
        $client = $this->createStub(FeedsApiClientInterface::class);
        $client->method('createProfile')->willThrowException(new \RuntimeException('Feeds API returned status 500'));
        $profile = $this->profile();

        self::assertFalse($this->registrar($client)->register($profile));
        self::assertNull($profile->getFeedsProfileId());

        self::assertCount(1, $this->records);
        [$level, $message, $context] = $this->records[0];
        self::assertSame(LogLevel::ERROR, $level);
        self::assertStringContainsString('migrate-to-feeds', $message);
        self::assertSame(2154, $context['profileId']);
        self::assertSame('Feeds API returned status 500', $context['error']);
        $this->assertNoIdentifierLogged();
    }

    public function testAProfileWithoutIdentifierIsNotSkippedSilently(): void
    {
        $client = $this->createMock(FeedsApiClientInterface::class);
        $client->expects(self::never())->method('createProfile');

        self::assertFalse($this->registrar($client)->register((new SocialNetworkProfile())->setId(2154)->setNetwork('homepage')));
        self::assertSame(LogLevel::ERROR, $this->records[0][0]);
    }

    public function testAnUnacceptableAddressIsNotSentToFeeds(): void
    {
        $client = $this->createMock(FeedsApiClientInterface::class);
        $client->expects(self::never())->method('createProfile');
        $profile = $this->profile()->setIdentifier('http://mustermann.internal/');

        self::assertFalse($this->registrar($client)->register($profile));
        self::assertNull($profile->getFeedsProfileId());
        self::assertSame(LogLevel::WARNING, $this->records[0][0]);
        $this->assertNoIdentifierLogged();
    }

    public function testASuccessStoresTheFeedsIdAndLogsNoIdentifier(): void
    {
        $client = $this->createStub(FeedsApiClientInterface::class);
        $client->method('createProfile')->willReturn(Profile::fromApiResponse(['id' => 9001, 'identifier' => self::IDENTIFIER]));
        $profile = $this->profile();

        self::assertTrue($this->registrar($client)->register($profile));
        self::assertSame(9001, $profile->getFeedsProfileId());
        $this->assertNoIdentifierLogged();
    }

    private function profile(): SocialNetworkProfile
    {
        return (new SocialNetworkProfile())->setId(2154)->setNetwork('homepage')->setIdentifier(self::IDENTIFIER);
    }

    private function assertNoIdentifierLogged(): void
    {
        foreach ($this->records as [, $message, $context]) {
            self::assertStringNotContainsString('mustermann', $message . json_encode(array_map(
                static fn (mixed $value): mixed => $value instanceof \Throwable ? $value->getMessage() : $value,
                $context,
            ), JSON_THROW_ON_ERROR));
        }
    }

    private function registrar(FeedsApiClientInterface $client): FeedsProfileRegistrar
    {
        $record = function (string $level, string $message, array $context): void {
            $this->records[] = [$level, $message, $context];
        };

        return new FeedsProfileRegistrar($client, new class($record) extends AbstractLogger {
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ($this->record)((string) $level, (string) $message, $context);
            }
        });
    }
}
