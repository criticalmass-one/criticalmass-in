<?php declare(strict_types=1);

namespace Tests\Command\OAuth2;

use App\Command\OAuth2\PurgeExpiredTokensCommand;
use App\OAuth2\ExpiredTokenPurger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class PurgeExpiredTokensCommandTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, bool>, bool, string}>
     */
    public static function runs(): iterable
    {
        yield 'Lauf' => [[], false, 'Removed 1 refresh token(s), 2 access token(s) and 3 authorization code(s).'];
        yield 'Probelauf' => [['--dry-run' => true], true, 'Would remove 1 refresh token(s)'];
    }

    /**
     * @param array<string, bool> $input
     */
    #[DataProvider('runs')]
    public function testReportsWhatThePurgerRemoved(array $input, bool $dryRun, string $expected): void
    {
        $purger = $this->createMock(ExpiredTokenPurger::class);
        $purger->expects(self::once())->method('purge')->with($dryRun)->willReturn(['refreshTokens' => 1, 'accessTokens' => 2, 'codes' => 3]);

        $tester = new CommandTester(new PurgeExpiredTokensCommand($purger));

        self::assertSame(0, $tester->execute($input));
        self::assertStringContainsString($expected, (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }
}
