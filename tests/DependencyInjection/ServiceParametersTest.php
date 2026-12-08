<?php declare(strict_types=1);

namespace Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Tote Parameter aus config/services.yaml (Rest von #1198).
 *
 * Die gestrichenen Eintraege las kein Dienst mehr; einige verlangten dafuer
 * Umgebungsvariablen (STRAVA_TOKEN, PHOTO_TSV_ACCESS_KEY,
 * INSTAGRAM_SCRAPER_PROXY_*), die nirgends gebraucht wurden. Der Test haelt
 * fest, dass sie weg bleiben und dass die noch gelesenen Nachbarn — vor allem
 * notification.mail.sender_address, das per #[Autowire] in LoginController,
 * ForumNotifier und ModerationMailer steckt — erhalten sind.
 */
class ServiceParametersTest extends KernelTestCase
{
    /** @return iterable<string, array{string}> */
    public static function gestrichenerParameter(): iterable
    {
        foreach ([
            'mailer_transport',
            'mailer_host',
            'mailer_user',
            'mailer_password',
            'mailer_port',
            'strava.token',
            'photo_tsv.access_key',
        ] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('gestrichenerParameter')]
    public function testGestrichenerParameterFehlt(string $name): void
    {
        self::bootKernel();

        $this->assertFalse(static::getContainer()->hasParameter($name));
    }

    /** @return iterable<string, array{string}> */
    public static function benoetigterParameter(): iterable
    {
        foreach ([
            'notification.mail.sender_address',
            'strava.client_id',
            'strava.secret',
            'timeline.ttl',
            'feeds.cache_ttl',
        ] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('benoetigterParameter')]
    public function testBenoetigterParameterBleibt(string $name): void
    {
        self::bootKernel();

        $this->assertTrue(static::getContainer()->hasParameter($name));
    }

    /**
     * request_listener.http_port/https_port setzt das FrameworkBundle selbst
     * (framework.router.http_port/https_port). Der eigene Eintrag in
     * services.yaml wiederholte nur dessen Standardwerte.
     */
    public function testRequestListenerPortsKommenAusDemFrameworkBundle(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->assertSame(80, $container->getParameter('request_listener.http_port'));
        $this->assertSame(443, $container->getParameter('request_listener.https_port'));
    }
}
