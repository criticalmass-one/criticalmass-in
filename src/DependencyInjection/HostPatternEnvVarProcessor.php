<?php declare(strict_types=1);

namespace App\DependencyInjection;

use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

/**
 * `%env(host_patterns:TRUSTED_HOSTS)%`: macht aus einer Liste von Hostnamen die
 * Muster fuer Symfonys trusted_hosts. Symfony liest dort regulaere Ausdruecke und
 * verankert sie nicht -- ein blosser Name passte auch auf laengere Namen, die ihn
 * enthalten.
 */
final class HostPatternEnvVarProcessor implements EnvVarProcessorInterface
{
    public function getEnv(string $prefix, string $name, \Closure $getEnv): string
    {
        $hosts = array_filter(array_map(trim(...), explode(',', (string) $getEnv($name))));

        return implode(',', array_map(
            static fn (string $host): string => '^' . preg_quote($host) . '$',
            $hosts,
        ));
    }

    /**
     * @return array<string, string>
     */
    public static function getProvidedTypes(): array
    {
        return ['host_patterns' => 'string'];
    }
}
