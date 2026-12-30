<?php declare(strict_types=1);

namespace Tests\Security;

use App\DependencyInjection\AppSecretEnvVarProcessor;
use App\Security\BlockedAccountChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Sicherheitsrelevante Einstellungen, die sich in der Testumgebung nicht
 * ausfuehren lassen (prod, Composer, .env.dist) — hier wenigstens festgehalten,
 * damit sie nicht still verschwinden.
 */
final class SecurityConfigurationTest extends TestCase
{
    private const PROJECT_DIR = __DIR__ . '/../..';

    /** @return array<string, mixed> */
    private function yaml(string $file): array
    {
        return Yaml::parseFile(self::PROJECT_DIR . '/' . $file, Yaml::PARSE_CUSTOM_TAGS);
    }

    public function testSessionCookieIsSecureInProd(): void
    {
        $config = $this->yaml('config/packages/framework.yaml');

        self::assertTrue($config['when@prod']['framework']['session']['cookie_secure'] ?? null);
        self::assertTrue($config['framework']['session']['cookie_httponly']);
        self::assertSame('lax', $config['framework']['session']['cookie_samesite']);
    }

    public function testSessionGarbageCollectionIsLeftToTheServerCron(): void
    {
        $session = $this->yaml('config/packages/framework.yaml')['framework']['session'];

        self::assertArrayNotHasKey('gc_probability', $session);
        self::assertArrayNotHasKey('gc_divisor', $session);
    }

    public function testNoFirewallSwitchesSecurityOffForTheApi(): void
    {
        $firewalls = $this->yaml('config/packages/security.yaml')['security']['firewalls'];

        foreach ($firewalls as $name => $firewall) {
            if (false === ($firewall['security'] ?? true)) {
                self::assertStringNotContainsString('api', (string) ($firewall['pattern'] ?? ''), sprintf('Firewall "%s"', $name));
            }
        }
    }

    public function testServiceFirewallStandsBeforeMain(): void
    {
        $names = array_keys($this->yaml('config/packages/security.yaml')['security']['firewalls']);

        self::assertLessThan(array_search('main', $names, true), array_search('api_service', $names, true));
    }

    public function testApiWritesNeedServiceToken(): void
    {
        $rules = $this->yaml('config/packages/security.yaml')['security']['access_control'];

        self::assertSame(['path' => '^/api', 'methods' => ['GET', 'HEAD', 'OPTIONS'], 'role' => 'PUBLIC_ACCESS'], $rules[0]);
        self::assertSame('^/api', $rules[1]['path']);
        self::assertArrayNotHasKey('methods', $rules[1]);
        self::assertSame('ROLE_API_WRITE', $rules[1]['role'] ?? null);

        $hierarchy = $this->yaml('config/packages/security.yaml')['security']['role_hierarchy'];
        $writers = array_keys(array_filter($hierarchy, static fn (array $roles): bool => \in_array('ROLE_API_WRITE', $roles, true)));
        self::assertSame(['ROLE_API_SERVICE', 'ROLE_API_TOKEN'], $writers);
        self::assertArrayNotHasKey('allow_if', $rules[1]);
    }

    public function testLoginIsThrottled(): void
    {
        $main = $this->yaml('config/packages/security.yaml')['security']['firewalls']['main'];

        self::assertSame(5, $main['login_throttling']['max_attempts']);
    }

    public function testOAuthLoginChecksTheState(): void
    {
        $owners = $this->yaml('config/packages/hwi_oauth.yaml')['hwi_oauth']['resource_owners'];

        foreach (['facebook', 'strava'] as $owner) {
            self::assertTrue($owners[$owner]['options']['csrf'] ?? null, $owner);
        }

        // Ohne eigene state-Pruefung keine Konto-Verknuepfung ueber das Bundle.
        self::assertArrayNotHasKey('connect', $this->yaml('config/packages/hwi_oauth.yaml')['hwi_oauth']);
    }

    public function testLoginLinkIsSingleUseAndNeedsAPost(): void
    {
        $main = $this->yaml('config/packages/security.yaml')['security']['firewalls']['main'];

        self::assertSame(['loginLinkFingerprint'], $main['login_link']['signature_properties']);
        self::assertSame(1, $main['login_link']['max_uses']);
        self::assertTrue($main['login_link']['check_post_only']);
        self::assertSame(600, $main['login_link']['lifetime']);
        self::assertSame('cache.login_link', $main['login_link']['used_link_cache']);

        // Verbrauchte Links ueberstehen einen Deploy: nicht unter var/cache, das
        // cache:clear austauscht, und kein Pool von framework.cache.
        self::assertArrayNotHasKey('cache.login_link', $this->yaml('config/packages/framework.yaml')['framework']['cache']['pools']);
        $pool = $this->yaml('config/services.yaml')['services']['cache.login_link'];
        self::assertSame('Symfony\\Component\\Cache\\Adapter\\FilesystemAdapter', $pool['class']);
        self::assertSame('%kernel.project_dir%/var/login_link/%kernel.environment%', $pool['arguments']['$directory']);
        self::assertSame(600, $pool['arguments']['$defaultLifetime']);
    }

    public function testLogoutNeedsACsrfToken(): void
    {
        $main = $this->yaml('config/packages/security.yaml')['security']['firewalls']['main'];

        self::assertTrue($main['logout']['enable_csrf']);
    }

    public function testRememberMeDependsOnTheSecurityStamp(): void
    {
        $main = $this->yaml('config/packages/security.yaml')['security']['firewalls']['main'];

        self::assertSame(['rememberMeFingerprint'], $main['remember_me']['signature_properties']);
    }

    public function testEveryFirewallWithAccountsChecksForBlockedAccounts(): void
    {
        $firewalls = $this->yaml('config/packages/security.yaml')['security']['firewalls'];

        foreach (['main', 'mcp', 'api_token'] as $name) {
            self::assertSame(BlockedAccountChecker::class, $firewalls[$name]['user_checker'] ?? null, $name);
        }

        self::assertTrue($firewalls['main']['user_checker_on_refresh']);
    }

    public function testEnvDistCarriesNoRealOAuthSecrets(): void
    {
        $env = (string) file_get_contents(self::PROJECT_DIR . '/.env.dist');

        // Die bis 12/2026 hier veroeffentlichten Werte.
        self::assertStringNotContainsString('62beb3cccb8b321cb6064d80d07e6517', $env);
        self::assertStringNotContainsString('504d229c4c02cdbc4ff722cd6de647f2', $env);

        foreach (['OAUTH_PASSPHRASE', 'OAUTH_ENCRYPTION_KEY'] as $name) {
            self::assertMatchesRegularExpression(sprintf('/^%s=ChangeMeInEnvLocal$/m', $name), $env);
        }
    }

    public function testComposerRefusesPackagesWithKnownAdvisories(): void
    {
        $composer = json_decode((string) file_get_contents(self::PROJECT_DIR . '/composer.json'), true, flags: \JSON_THROW_ON_ERROR);

        self::assertTrue($composer['config']['audit']['block-insecure'] ?? null);
    }

    public function testRememberMeCookieIsSecureInProd(): void
    {
        $prod = $this->yaml('config/packages/security.yaml')['when@prod']['security']['firewalls'] ?? [];

        self::assertSame(['main' => ['remember_me' => ['secure' => true]]], $prod);
    }

    /**
     * Neue Passkeys pruefen die Person. Die Anmeldung verlangt es nicht, solange es
     * Schluessel ohne diese Pruefung geben kann.
     */
    public function testNewPasskeysVerifyThePerson(): void
    {
        $config = $this->yaml('config/packages/webauthn.yaml')['webauthn'];

        self::assertSame('required', $config['creation_profiles']['default']['authenticator_selection_criteria']['user_verification']);
        self::assertSame('preferred', $config['request_profiles']['default']['user_verification']);
        // Der Browser darf die Vorgabe nicht abschwaechen (Vorgabe des Bundles: aus).
        self::assertArrayNotHasKey('client_override_policy', $config);
    }

    public function testTheApplicationSecretIsChecked(): void
    {
        self::assertSame('%env(app_secret:APP_SECRET)%', $this->yaml('config/packages/framework.yaml')['framework']['secret']);
        self::assertArrayNotHasKey('kernel.secret', $this->yaml('config/services.yaml')['parameters']);

        preg_match('/^APP_SECRET=(.*)$/m', (string) file_get_contents(self::PROJECT_DIR . '/.env.dist'), $match);
        $this->expectException(RuntimeException::class);
        (new AppSecretEnvVarProcessor('prod'))->getEnv('app_secret', 'APP_SECRET', static fn (): string => $match[1]);
    }

    public function testTheOAuthEncryptionKeyIsChecked(): void
    {
        $server = $this->yaml('config/packages/league_oauth2_server.yaml')['league_oauth2_server']['authorization_server'];
        self::assertSame('%env(resolve:app_secret:OAUTH_ENCRYPTION_KEY)%', $server['encryption_key']);

        preg_match('/^OAUTH_ENCRYPTION_KEY=(.*)$/m', (string) file_get_contents(self::PROJECT_DIR . '/.env.dist'), $match);
        $this->expectException(RuntimeException::class);
        (new AppSecretEnvVarProcessor('prod'))->getEnv('app_secret', 'OAUTH_ENCRYPTION_KEY', static fn (): string => $match[1]);
    }
}
