<?php declare(strict_types=1);

namespace Tests\Mcp;

use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpWriteLogger;
use App\Mcp\Tool\McpToolInterface;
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
        yield 'ID als Kommazahl' => [['postId' => 5.0], '{"status":"ok"}', 'postId=5', true];
        yield 'ID als Text' => [['postId' => str_repeat(' ', 60) . '5'], '{"status":"ok"}', 'postId=5', true];
        yield 'ID ohne Zahl' => [['postId' => 'Text'], null, '', false];
        yield 'fuehrende Leerzeichen' => [['citySlug' => str_repeat(' ', 60) . 'hamburg'], '{"status":"ok"}', 'citySlug=hamburg', true];
        yield 'Steuerzeichen' => [['citySlug' => "ham\0burg\n"], null, 'citySlug=hamburg', false];
        yield 'nicht im Schema' => [['aId' => str_repeat('a', 60), 'textSlug' => 'Text', 'postId' => 5], '{"status":"ok"}', 'postId=5', true];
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

        (new McpWriteLogger($connection, new NullLogger(), $actor))->log($this->tool(), $arguments, $result);
    }

    public function testAFailureOnlyEndsUpInTheLog(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('insert')->willThrowException(new \RuntimeException('down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        (new McpWriteLogger($connection, $logger, $this->createStub(McpActor::class)))->log($this->tool(), [], null);
    }

    private function tool(): McpToolInterface
    {
        $tool = $this->createStub(McpToolInterface::class);
        $tool->method('name')->willReturn('tool');
        $tool->method('inputSchema')->willReturn(['type' => 'object', 'properties' => [
            'citySlug' => ['type' => 'string'],
            'rideIdentifier' => ['type' => 'string'],
            'photoId' => ['type' => 'integer'],
            'postId' => ['type' => 'integer'],
            'message' => ['type' => 'string'],
        ]]);

        return $tool;
    }
}
