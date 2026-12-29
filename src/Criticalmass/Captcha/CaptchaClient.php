<?php declare(strict_types=1);

namespace App\Criticalmass\Captcha;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Prüft Lösungen des eigenen Captchas (captcha.maltehuebner.dev).
 *
 * Das Widget (templates/Captcha/_widget.html.twig) schreibt die Lösung als JSON
 * in das Feld `captcha-solution`; geprüft wird sie per POST /api/v1/verify mit
 * dem API-Secret der Site. IP-Adresse und User-Agent gehen mit, damit der
 * Captcha-Server sie dem Captcha in Statistik und Risikobewertung zuordnen kann.
 *
 * Fail-closed: Ist der Server nicht erreichbar oder lehnt er ab, gilt das
 * Captcha als nicht bestanden.
 */
class CaptchaClient implements CaptchaInterface
{
    public const string SOLUTION_FIELD = 'captcha-solution';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        #[Autowire('%captcha_server_url%')]
        private readonly string $serverUrl,
        #[Autowire('%captcha_site_key%')]
        private readonly string $siteKey,
        #[Autowire('%captcha_api_secret%')]
        private readonly string $apiSecret,
    ) {
    }

    public function checkCaptcha(Request $request): bool
    {
        $solution = $this->decodeSolution($request);

        if (null === $solution) {
            return false;
        }

        try {
            $response = $this->httpClient->request('POST', rtrim($this->serverUrl, '/') . '/api/v1/verify', [
                'timeout' => 5,
                'max_redirects' => 0,
                'json' => [
                    'secret' => $this->apiSecret,
                    'sitekey' => $this->siteKey,
                    // Leeres Objekt statt leerem Array, damit der Server ein JSON-Objekt bekommt.
                    // Auch eine leere Lösung geht an den Server, damit er sie zählt.
                    'solution' => [] === $solution ? new \stdClass() : $solution,
                    'remoteip' => $request->getClientIp(),
                    'useragent' => $request->headers->get('User-Agent'),
                ],
            ]);

            $statusCode = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (HttpClientExceptionInterface $exception) {
            $this->logger->warning('Captcha-Prüfung fehlgeschlagen: {message}', ['message' => $exception->getMessage()]);

            return false;
        }

        if (200 !== $statusCode && 400 !== $statusCode) {
            // 403 = Sitekey/Secret falsch oder Site deaktiviert, 5xx = Serverproblem
            $this->logger->warning('Captcha-Server antwortete mit Status {status}: {error}', [
                'status' => $statusCode,
                'error' => $data['error'] ?? '',
            ]);
        }

        return 200 === $statusCode && true === ($data['success'] ?? false);
    }

    /**
     * Fehlt das Feld (Widget nicht geladen), wird eine leere Lösung geprüft;
     * ungültiges JSON ergibt null.
     *
     * @return array<string, mixed>|null
     */
    private function decodeSolution(Request $request): ?array
    {
        $raw = $request->request->get(self::SOLUTION_FIELD);
        $solution = is_string($raw) && '' !== $raw ? json_decode($raw, true) : [];

        return is_array($solution) ? $solution : null;
    }
}
