<?php declare(strict_types=1);

namespace App\DependencyInjection;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * `%env(app_secret:NAME)%`: gibt ein Geheimnis der Anwendung zurueck -- APP_SECRET
 * (signiert Links, Cookies und Formulare) und OAUTH_ENCRYPTION_KEY (verschluesselt
 * Codes und Refresh-Tokens). Ausserhalb von dev und test muss es ein
 * eigenes sein -- leer, der Platzhalter aus .env.dist und Werte, die einmal in der
 * Versionsgeschichte standen, brechen mit einer Meldung ab.
 */
final readonly class AppSecretEnvVarProcessor implements EnvVarProcessorInterface
{
    /** Platzhalter aus .env.dist. */
    private const array PLACEHOLDERS = ['change-me', 'ChangeMeInEnvLocal'];

    /** SHA-256 der Werte aus der oeffentlichen Versionsgeschichte. */
    private const array PUBLISHED = [
        'e7c013e5d7edced3245e294b1646923dc4a8cece5f1fee2ecaa2ca07ffb001ed',
        '7857dd89c3f1e0be177a14384bd568dfce55c906a00bb84a7210bfd06ef9ee2f',
        'a9d5d986ae0c2504c90e9ac7acce8e88cd52cea47c2ddf529aeff1846dfeaee6',
        'fa8f7ed23f7ce2ada1d8c9c80e90895eb8b25b9f5f989e29d99ed6e74498eae3',
        '982def2bc68a91c60e66bdfe27feef36cfe42ae8cf72c1b215ae4c7ab6b19a07',
        '4009ac3022cd625bfa74093afa2c9a3de8d956fe40cbdf3bb1586c730fbf2912',
        '7656116124554eb76e77266748bad0d6e14cfcb8e819cf7439eb67cccfb80514',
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
            || \in_array($secret, self::PLACEHOLDERS, true)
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
