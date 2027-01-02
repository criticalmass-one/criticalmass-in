<?php declare(strict_types=1);

namespace App\OAuth2;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Bindet die Zustimmung auf der Consent-Seite an genau die Anfrage, für die
 * sie gezeigt wurde (Fund F4 vom 21.12.2026).
 *
 * Vorher galt eine Zustimmung je client_id und der Rücksprung ging an eine
 * URL aus dem Formular. Jetzt:
 *
 * - Beim Anzeigen legt der Listener die Anfrage unter einer Zufallskennung in
 *   der Sitzung ab (Fingerabdruck über Client, redirect_uri, Scopes, state,
 *   code_challenge und Nutzer, dazu die Query für den Rücksprung).
 * - Das Formular schickt nur diese Kennung mit einem CSRF-Token zurück. Der
 *   Rücksprung geht immer an /authorize mit der gespeicherten Query, nie an
 *   eine Adresse aus dem Request.
 * - Die Entscheidung gilt genau einmal und nur für denselben Fingerabdruck.
 *
 * Schreibrechte (Fund F5) gibt es nur, wenn ein Administrator sie auf der
 * Consent-Seite einzeln ankreuzt. Die Auswahl merkt sich ein Cache-Eintrag je
 * Client, Nutzer und code_challenge der Anfrage, den der
 * {@see \App\EventListener\OAuth2ScopeResolveListener} beim Tausch des Codes
 * über den code_verifier einlöst; ohne ihn fallen die Schreib-Scopes weg.
 */
class AuthorizationConsent
{
    /** Request-Attribut: Der Nutzer hat ueber genau diese Anfrage entschieden. */
    public const string DECIDED_ATTRIBUTE = '_oauth2_consent_decided';

    private const string PENDING_KEY = 'oauth2_consent_pending';
    private const string DECISIONS_KEY = 'oauth2_consent_decisions';
    private const int MAX_PENDING = 10;
    private const int PENDING_TTL = 1800;
    private const int WRITE_GRANT_TTL = 600;

    public function __construct(
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
        #[Autowire(service: 'cache.app')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @param list<string> $scopes
     */
    public function fingerprint(
        string $clientId,
        ?string $redirectUri,
        array $scopes,
        ?string $state,
        ?string $codeChallenge,
        string $userIdentifier,
    ): string {
        sort($scopes);

        return hash_hmac('sha256', json_encode([
            $clientId,
            $redirectUri,
            $scopes,
            $state,
            $codeChallenge,
            $userIdentifier,
        ], JSON_THROW_ON_ERROR), $this->secret . '|oauth2_consent');
    }

    /**
     * Merkt sich eine angezeigte Anfrage und gibt ihre Kennung zurück.
     *
     * @param array<string, mixed> $query
     * @param list<string>         $writeScopes Schreibrechte, die auf der Seite zur Wahl stehen
     */
    public function storePending(SessionInterface $session, string $fingerprint, array $query, array $writeScopes): string
    {
        $requestId = bin2hex(random_bytes(16));

        $pending = $this->pendingRequests($session);
        $pending[$requestId] = [
            'fingerprint' => $fingerprint,
            'query' => $query,
            'write' => $writeScopes,
            'created' => time(),
        ];

        // Nur die jüngsten Anfragen behalten, die Sitzung soll nicht wachsen.
        $pending = array_slice($pending, -self::MAX_PENDING, null, true);
        $session->set(self::PENDING_KEY, $pending);

        return $requestId;
    }

    /**
     * Liest eine angezeigte Anfrage und entfernt sie (genau einmal).
     *
     * @return array{fingerprint: string, query: array<string, mixed>, write: list<string>, created: int}|null
     */
    public function takePending(SessionInterface $session, string $requestId): ?array
    {
        $pending = $this->pendingRequests($session);

        if (!isset($pending[$requestId])) {
            return null;
        }

        $entry = $pending[$requestId];
        unset($pending[$requestId]);
        $session->set(self::PENDING_KEY, $pending);

        if ($entry['created'] < time() - self::PENDING_TTL) {
            return null;
        }

        return $entry;
    }

    public function recordDecision(SessionInterface $session, string $fingerprint, bool $approved): void
    {
        $decisions = $session->get(self::DECISIONS_KEY, []);
        $decisions = is_array($decisions) ? $decisions : [];
        $decisions[$fingerprint] = $approved;
        $session->set(self::DECISIONS_KEY, array_slice($decisions, -self::MAX_PENDING, null, true));
    }

    /**
     * Liefert die Entscheidung für genau diese Anfrage und verbraucht sie.
     */
    public function takeDecision(SessionInterface $session, string $fingerprint): ?bool
    {
        $decisions = $session->get(self::DECISIONS_KEY, []);

        if (!is_array($decisions) || !array_key_exists($fingerprint, $decisions)) {
            return null;
        }

        $approved = (bool) $decisions[$fingerprint];
        unset($decisions[$fingerprint]);
        $session->set(self::DECISIONS_KEY, $decisions);

        return $approved;
    }

    /**
     * Merkt sich die einzeln angekreuzten Schreibrechte für genau die
     * angezeigte Anfrage: gebunden an Client, Nutzer und die code_challenge
     * (PKCE) dieser Anfrage. Ein Code aus einer anderen Anfrage desselben
     * Clients — etwa ein zweiter Tab ohne Haken — trifft den Eintrag nicht.
     *
     * @param list<string> $scopes
     */
    public function grantWriteScopes(string $clientId, string $userIdentifier, ?string $codeChallenge, ?string $codeChallengeMethod, array $scopes): void
    {
        $item = $this->cache->getItem($this->writeGrantKey($clientId, $userIdentifier, ...self::challengeOf($codeChallenge, $codeChallengeMethod)));
        $item->set($scopes);
        $item->expiresAfter(self::WRITE_GRANT_TTL);
        $this->cache->save($item);
    }

    /**
     * Entfernt eine Freigabe für dieselbe Anfrage, etwa wenn der Nutzer sie
     * ein zweites Mal ohne Haken bestätigt.
     */
    public function revokeWriteGrant(string $clientId, string $userIdentifier, ?string $codeChallenge, ?string $codeChallengeMethod): void
    {
        $this->cache->deleteItem($this->writeGrantKey($clientId, $userIdentifier, ...self::challengeOf($codeChallenge, $codeChallengeMethod)));
    }

    /**
     * Löst beim Tausch des Codes eine Freigabe ein (genau einmal). Der
     * code_verifier aus dem Token-Request führt zur code_challenge der
     * Anfrage zurück, für die der Haken gesetzt wurde.
     *
     * @return list<string> die freigegebenen Schreibrechte
     */
    public function consumeWriteGrant(string $clientId, string $userIdentifier, ?string $codeVerifier): array
    {
        $candidates = null === $codeVerifier || '' === $codeVerifier
            ? [['none', '']]
            : [
                ['S256', rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=')],
                ['plain', $codeVerifier],
            ];

        foreach ($candidates as [$method, $challenge]) {
            $key = $this->writeGrantKey($clientId, $userIdentifier, $method, $challenge);
            $item = $this->cache->getItem($key);

            if (!$item->isHit()) {
                continue;
            }

            $this->cache->deleteItem($key);

            $scopes = $item->get();

            return \is_array($scopes) ? array_values($scopes) : [];
        }

        return [];
    }

    /**
     * @return array{string, string}
     */
    private static function challengeOf(?string $codeChallenge, ?string $codeChallengeMethod): array
    {
        if (null === $codeChallenge || '' === $codeChallenge) {
            return ['none', ''];
        }

        // Ohne Angabe gilt nach RFC 7636 „plain“.
        return ['S256' === $codeChallengeMethod ? 'S256' : 'plain', $codeChallenge];
    }

    private function writeGrantKey(string $clientId, string $userIdentifier, string $method, string $challenge): string
    {
        return 'oauth2_write_grant_' . hash('sha256', implode("\0", [$clientId, mb_strtolower($userIdentifier), $method, $challenge]));
    }

    /**
     * @return array<string, array{fingerprint: string, query: array<string, mixed>, write: list<string>, created: int}>
     */
    private function pendingRequests(SessionInterface $session): array
    {
        $pending = $session->get(self::PENDING_KEY, []);

        return is_array($pending) ? $pending : [];
    }
}
