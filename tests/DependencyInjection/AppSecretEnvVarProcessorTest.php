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

    private static function testKey(string $file): string
    {
        preg_match('/name="OAUTH_ENCRYPTION_KEY" value="([^"]+)"/', (string) file_get_contents(__DIR__ . '/../../' . $file), $match);

        return $match[1];
    }

    /** @return iterable<string, array{string}> */
    public static function unusable(): iterable
    {
        yield 'leer' => [''];
        yield 'Leerraum' => ['  '];
        yield 'Platzhalter aus .env.dist' => ['change-me'];
        yield 'Platzhalter fuer OAuth2 aus .env.dist' => ['ChangeMeInEnvLocal'];

        foreach (['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'] as $file) {
            yield 'Schluessel aus ' . $file => [self::testKey($file)];
        }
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
