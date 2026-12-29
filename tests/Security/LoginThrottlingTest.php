<?php declare(strict_types=1);

namespace Tests\Security;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

/**
 * Das Einloesen des Mail-Links (/login_check) ist gedrosselt: Nach fuenf
 * Fehlversuchen fuer dieselbe Adresse wird der sechste gar nicht mehr
 * geprueft. Ohne diese Bremse liessen sich Signaturen beliebig oft raten.
 */
class LoginThrottlingTest extends WebTestCase
{
    private function lastError(KernelBrowser $client): ?AuthenticationException
    {
        $error = $client->getRequest()->getSession()->get(SecurityRequestAttributes::AUTHENTICATION_ERROR);

        return $error instanceof AuthenticationException ? $error : null;
    }

    public function testSixthInvalidLoginLinkForTheSameAddressIsThrottled(): void
    {
        $client = static::createClient();

        // Eindeutige Adresse: Der Limiter-Speicher ueberdauert Testlaeufe (var/cache/test).
        $email = sprintf('throttle-%s@example.org', bin2hex(random_bytes(6)));
        $query = ['user' => $email, 'expires' => time() + 600, 'hash' => 'geraten'];

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $client->request('POST', '/login_check', $query);

            self::assertTrue($client->getResponse()->isRedirection());
            self::assertNotInstanceOf(
                TooManyLoginAttemptsAuthenticationException::class,
                $this->lastError($client),
                sprintf('Versuch %d darf noch nicht gedrosselt sein.', $attempt),
            );
        }

        $client->request('POST', '/login_check', $query);

        self::assertTrue($client->getResponse()->isRedirection());
        self::assertInstanceOf(TooManyLoginAttemptsAuthenticationException::class, $this->lastError($client));
    }
}
