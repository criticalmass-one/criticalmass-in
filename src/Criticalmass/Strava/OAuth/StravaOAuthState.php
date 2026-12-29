<?php declare(strict_types=1);

namespace App\Criticalmass\Strava\OAuth;

use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Der state des Strava-Track-Imports (StravaController). Ohne ihn koennte eine
 * fremde Seite einem angemeldeten Besucher ihren eigenen Autorisierungscode
 * unterschieben, und seine Tracks kaemen aus dem Strava-Konto des Angreifers
 * (Fund F6, Geschwisterstelle zum OAuth-Login).
 *
 * Der state gehoert zur Sitzung und gilt genau einmal.
 */
final class StravaOAuthState
{
    private const string SESSION_KEY = 'strava_oauth_state';

    public function issue(SessionInterface $session): string
    {
        $state = bin2hex(random_bytes(32));
        $session->set(self::SESSION_KEY, $state);

        return $state;
    }

    public function consume(SessionInterface $session, mixed $state): bool
    {
        $expected = $session->remove(self::SESSION_KEY);

        return \is_string($expected) && '' !== $expected && \is_string($state) && hash_equals($expected, $state);
    }
}
