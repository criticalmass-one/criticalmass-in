<?php declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Baut die Content-Security-Policy. Welche Quelle wofuer gebraucht wird, steht in
 * docs/content-security-policy.md; der ContentSecurityPolicyTest prueft, dass die
 * Vorlagen ohne Inline-Skripte und fremde Skripte auskommen.
 *
 * CSP_ENFORCE=1 schaltet sie scharf, sonst meldet der Browser Verstoesse nur.
 */
final class ContentSecurityPolicy
{
    /** Pfad, an den Browser Verstoesse melden (CspReportController). */
    public const string REPORT_PATH = '/csp-report';

    /** Bekommt die Seitenaufrufe, siehe public/js/matomo-init.js. */
    private const string MATOMO = 'https://matomo.caldera.cc';

    /** Kacheln, Kartenstil und Ortssuche, siehe assets/lib/map_sources.js. */
    private const string MAPS = 'https://maps.jetzt';

    /** Eigene Hosts: In Beitraegen bleiben deren Bilder Bilder (ForeignImageProcessor). */
    private const array OWN_HOSTS = [
        'https://criticalmass.in',
        'https://*.criticalmass.in',
        'https://criticalmass.one',
        'https://*.criticalmass.one',
    ];

    public function __construct(
        #[Autowire('%env(bool:CSP_ENFORCE)%')]
        private readonly bool $enforced,
        #[Autowire('%captcha_server_url%')]
        private readonly string $captchaServerUrl,
        #[Autowire('%env(MAPS_JETZT_URL)%')]
        private readonly string $staticMapUrl,
    ) {
    }

    public function headerName(): string
    {
        return $this->enforced ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';
    }

    /**
     * @param bool $embeddable           darf in fremden Seiten stehen (Stadt-Widget)
     * @param bool $formLeadsToOtherSite ein Formular der Seite endet per Weiterleitung auf einer anderen Seite
     */
    public function headerValue(bool $embeddable = false, bool $formLeadsToOtherSite = false): string
    {
        $directives = [
            'default-src' => ["'self'"],
            'base-uri' => ["'self'"],
            'object-src' => ["'none'"],
            'frame-ancestors' => [$embeddable ? '*' : "'self'"],
            // Browser pruefen auch die Weiterleitungen nach dem Absenden.
            'form-action' => $formLeadsToOtherSite ? ["'self'", 'https:', 'http:'] : ["'self'"],
            // blob: Vorschaubilder im Upload und Kartensymbole.
            'img-src' => ["'self'", 'data:', 'blob:', ...self::OWN_HOSTS, self::MAPS, self::origin($this->staticMapUrl), self::MATOMO],
            'font-src' => ["'self'", 'data:'],
            // style-Attribute in Vorlagen, Leaflet und MapLibre.
            'style-src' => ["'self'", "'unsafe-inline'"],
            'script-src' => ["'self'"],
            // blob: Das Captcha rechnet in einem Worker aus einer blob:-Adresse.
            'worker-src' => ["'self'", 'blob:'],
            'connect-src' => ["'self'", self::MAPS, self::MATOMO, self::origin($this->captchaServerUrl)],
            'report-uri' => [self::REPORT_PATH],
        ];

        $parts = [];

        foreach ($directives as $name => $sources) {
            $parts[] = $name . ' ' . implode(' ', array_unique(array_filter($sources)));
        }

        return implode('; ', $parts);
    }

    /**
     * Schema, Host und Port einer Adresse; leer, wenn sie keine Web-Adresse ist.
     */
    private static function origin(string $url): string
    {
        return 1 === preg_match('~^https?://[a-z0-9.-]+(?::\d+)?(?=/|$)~i', $url, $matches) ? $matches[0] : '';
    }
}
