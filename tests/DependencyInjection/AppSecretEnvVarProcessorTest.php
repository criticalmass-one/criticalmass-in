<?php declare(strict_types=1);

namespace Tests\DependencyInjection;

use App\DependencyInjection\AppSecretEnvVarProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

final class AppSecretEnvVarProcessorTest extends TestCase
{
    private function secret(string $environment, string $value): string
    {
        return (new AppSecretEnvVarProcessor($environment))->getEnv('app_secret', 'APP_SECRET', static fn (): string => $value);
    }

    /** @return iterable<string, array{string}> */
    public static function unusable(): iterable
    {
        yield 'leer' => [''];
        yield 'Leerraum' => ['  '];
        yield 'Platzhalter aus .env.dist' => ['change-me'];
    }

    #[DataProvider('unusable')]
    public function testUnusableSecretsAreRefusedInProd(string $value): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_SECRET');
        $this->secret('prod', $value);
    }

    #[DataProvider('unusable')]
    public function testDevAndTestRunWithThePlaceholder(string $value): void
    {
        self::assertSame($value, $this->secret('dev', $value));
        self::assertSame($value, $this->secret('test', $value));
    }

    public function testAnOwnSecretIsPassedOnUnchanged(): void
    {
        self::assertSame(' eigener Wert ', $this->secret('prod', ' eigener Wert '));
    }
}
