<?php declare(strict_types=1);

namespace Tests\Mcp;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpWriteLogger;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class McpWriteLoggerTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, string|null, string, bool}>
     */
    public static function calls(): iterable
    {
        yield 'neues Objekt' => [['citySlug' => 'hamburg', 'post' => ['message' => 'Text']], '{"id":7,"message":"Text"}', 'citySlug=hamburg id=7', true];
        yield 'bestehendes Objekt' => [['photoId' => 12, 'photo' => ['description' => 'Text']], '{"status":"ok"}', 'photoId=12', true];
        yield 'Tour' => [['citySlug' => 'hamburg', 'rideIdentifier' => '2026-12-25', 'status' => 'yes'], null, 'citySlug=hamburg rideIdentifier=2026-12-25', false];
        yield 'verschachtelte Kennung' => [['postId' => ['Text'], 'message' => 'Text'], null, '', false];
        yield 'ueberlange Kennung' => [['citySlug' => str_repeat('a', 500)], null, 'citySlug=' . str_repeat('a', 60), false];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('calls')]
    public function testOnlyIdentifiersAreStored(array $arguments, ?string $result, string $target, bool $success): void
    {
        $actor = $this->createStub(McpActor::class);
        $actor->method('clientId')->willReturn('app');

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('insert')->willReturnCallback(static function (string $table, array $row) use ($target, $success): int {
            self::assertSame('mcp_write_log', $table);
            self::assertSame('app', $row['client_id']);
            self::assertSame('tool', $row['tool']);
            self::assertSame($target, $row['target']);
            self::assertSame($success, $row['success']);

            return 1;
        });

        (new McpWriteLogger($connection, new NullLogger(), $actor))->log('tool', $arguments, $result);
    }

    public function testAFailureOnlyEndsUpInTheLog(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('insert')->willThrowException(new \RuntimeException('down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        (new McpWriteLogger($connection, $logger, $this->createStub(McpActor::class)))->log('tool', [], null);
    }
}
