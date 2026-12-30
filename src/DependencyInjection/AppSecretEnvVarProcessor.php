<?php declare(strict_types=1);

namespace App\DependencyInjection;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * `%env(app_secret:APP_SECRET)%`: gibt das Geheimnis zurueck, mit dem die Anwendung
 * Links, Cookies und Formulare signiert. Ausserhalb von dev und test muss es ein
 * eigenes sein -- leer, der Platzhalter aus .env.dist und Werte, die einmal in der
 * Versionsgeschichte standen, brechen mit einer Meldung ab.
 */
final readonly class AppSecretEnvVarProcessor implements EnvVarProcessorInterface
{
    private const string PLACEHOLDER = 'change-me';

    /** SHA-256 der Werte aus der oeffentlichen Versionsgeschichte. */
    private const array PUBLISHED = [
        'e7c013e5d7edced3245e294b1646923dc4a8cece5f1fee2ecaa2ca07ffb001ed',
        '7857dd89c3f1e0be177a14384bd568dfce55c906a00bb84a7210bfd06ef9ee2f',
    ];

    public function __construct(
        #[Autowire('%kernel.environment%')] private string $environment,
    ) {
    }

    public function getEnv(string $prefix, string $name, \Closure $getEnv): string
    {
        $secret = (string) $getEnv($name);

        if (\in_array($this->environment, ['dev', 'test'], true)) {
            return $secret;
        }

        if ('' === trim($secret)
            || self::PLACEHOLDER === $secret
            || \in_array(hash('sha256', $secret), self::PUBLISHED, true)) {
            throw new RuntimeException(sprintf('%s ist leer oder ein oeffentlich bekannter Wert. Lege in der .env.local einen eigenen fest, etwa mit: php -r "echo bin2hex(random_bytes(32));"', $name));
        }

        return $secret;
    }

    /**
     * @return array<string, string>
     */
    public static function getProvidedTypes(): array
    {
        return ['app_secret' => 'string'];
    }
}
