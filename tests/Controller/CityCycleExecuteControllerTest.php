<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\CityCycle;
use App\Entity\Ride;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

class CityCycleExecuteControllerTest extends AbstractControllerTestCase
{
    private const string USER = 'testuser@criticalmass.in';

    /** Anfragen an den ride-generator, die der Test gesehen hat. */
    private int $generatorCalls = 0;

    /** Antwort des ride-generators. */
    private string $generatorResponse = '[]';

    /** @var list<string> Kopfzeilen der letzten Anfrage an den ride-generator. */
    private array $generatorHeaders = [];

    protected function tearDown(): void
    {
        unset($_ENV['CRITICALMASS_RIDE_GENERATOR_TOKEN'], $_SERVER['CRITICALMASS_RIDE_GENERATOR_TOKEN']);

        parent::tearDown();
    }

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();

        $this->generatorCalls = 0;

        // Der Tourengenerator liefert ohne Vorgabe keine Touren, so legt der Test nichts an.
        static::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            ++$this->generatorCalls;
            $this->generatorHeaders = $options['headers'];

            return new MockResponse($this->generatorResponse);
        }));

        $this->loginAs($client, self::USER);
        $this->resetLimiter();

        return $client;
    }

    /** Der Begrenzer liegt in var/cache/test und überdauert Läufe — vorher leeren. */
    private function resetLimiter(): void
    {
        $this->limiter()->reset();
    }

    private function limiter(): \Symfony\Component\RateLimiter\LimiterInterface
    {
        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.cycle_execute');

        return $factory->create('user-' . $this->getUser(self::USER)->getId());
    }

    private function cycle(string $citySlug): CityCycle
    {
        return static::getContainer()->get('doctrine')->getRepository(CityCycle::class)
            ->createQueryBuilder('cc')
            ->join('cc.city', 'c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :slug')
            ->setParameter('slug', $citySlug)
            ->orderBy('cc.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleResult();
    }

    private function preview(KernelBrowser $client, string $citySlug, CityCycle $cycle): Crawler
    {
        $crawler = $client->request('GET', sprintf('/%s/cycles/%d/execute', $citySlug, $cycle->getId()));
        $this->assertResponseIsSuccessful();

        $crawler = $client->submit($crawler->selectButton('Weiter zur Vorschau')->form());
        $this->assertResponseIsSuccessful();

        return $crawler;
    }

    private function countRides(): int
    {
        return (int) static::getContainer()->get('doctrine')->getRepository(Ride::class)
            ->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function generatorTokenProvider(): iterable
    {
        yield 'kein Token' => ['', []];
        yield 'nur Leerzeichen' => [' ', []];
        yield 'Token gesetzt' => ['generator-token', ['X-API-Token: generator-token']];
    }

    /**
     * @param list<string> $expectedHeaders
     */
    #[DataProvider('generatorTokenProvider')]
    public function testPreviewSendsTheGeneratorTokenOnlyWhenConfigured(string $token, array $expectedHeaders): void
    {
        $_ENV['CRITICALMASS_RIDE_GENERATOR_TOKEN'] = $_SERVER['CRITICALMASS_RIDE_GENERATOR_TOKEN'] = $token;

        $this->preview($this->client(), 'hamburg', $this->cycle('hamburg'));

        self::assertSame(1, $this->generatorCalls);
        self::assertContains('Content-Type: application/json', $this->generatorHeaders);
        self::assertSame($expectedHeaders, array_values(preg_grep('/^X-API-Token:/i', $this->generatorHeaders)));
    }

    /**
     * Beide Layouts geben Flash-Meldungen escaped aus. HTML im Text erschiene
     * dort als sichtbare Tags.
     */
    public function testPersistFlashContainsNoMarkup(): void
    {
        $client = $this->client();
        $cycle = $this->cycle('hamburg');

        $crawler = $this->preview($client, 'hamburg', $cycle);

        $client->submit($crawler->filter('form[action*="execute-persist"]')->form());
        $this->assertResponseRedirects();

        $crawler = $client->followRedirect();

        $alert = $crawler->filter('.alert-success');
        self::assertCount(1, $alert);
        self::assertSame('Es wurden 0 Touren automatisch angelegt.', trim($alert->text()));
        self::assertSame(2, $this->generatorCalls, 'Vorschau und Speichern fragen je einmal den Generator.');
    }

    public function testPersistNeedsPostAndAValidToken(): void
    {
        $client = $this->client();
        $cycle = $this->cycle('hamburg');

        $form = $this->preview($client, 'hamburg', $cycle)->filter('form[action*="execute-persist"]')->form();
        $callsAfterPreview = $this->generatorCalls;
        $target = sprintf('/hamburg/cycles/%d/execute', $cycle->getId());

        $client->request('GET', $form->getUri(), $form->getPhpValues());
        $this->assertResponseRedirects($target);

        $client->request('POST', $form->getUri(), ['_token' => 'falsch'] + $form->getPhpValues());
        $this->assertResponseRedirects($target);

        self::assertSame($callsAfterPreview, $this->generatorCalls);
    }

    /**
     * F9: Der Speichern-Schritt nahm Zeitstempel ungeprueft an. fromDate=1 und ein
     * Ende im Jahr 2100 liessen den Generator Touren ueber 130 Jahre erzeugen.
     */
    public function testPersistRejectsPeriodBeyondLimits(): void
    {
        $client = $this->client();
        $cycle = $this->cycle('hamburg');
        $ridesBefore = $this->countRides();

        $crawler = $this->preview($client, 'hamburg', $cycle);
        $callsAfterPreview = $this->generatorCalls;

        $form = $crawler->filter('form[action*="execute-persist"]')->form();
        $form['fromDate']->setValue('1');
        $form['untilDate']->setValue('4102444800');
        $client->submit($form);

        $this->assertResponseRedirects(sprintf('/hamburg/cycles/%d/execute', $cycle->getId()));
        self::assertSame($callsAfterPreview, $this->generatorCalls, 'Der Generator darf für einen unzulässigen Zeitraum nicht gefragt werden.');
        self::assertSame($ridesBefore, $this->countRides());

        $crawler = $client->followRedirect();
        self::assertCount(1, $crawler->filter('.alert-danger'));
    }

    /**
     * F9: Auch nur das Ende zu weit in der Zukunft wird abgelehnt.
     */
    public function testPersistRejectsUntilMoreThanTwelveMonthsAhead(): void
    {
        $client = $this->client();
        $cycle = $this->cycle('hamburg');

        $crawler = $this->preview($client, 'hamburg', $cycle);
        $callsAfterPreview = $this->generatorCalls;

        $form = $crawler->filter('form[action*="execute-persist"]')->form();
        $form['untilDate']->setValue((string) (new \DateTime('+25 months'))->getTimestamp());
        $client->submit($form);

        $this->assertResponseRedirects(sprintf('/hamburg/cycles/%d/execute', $cycle->getId()));
        self::assertSame($callsAfterPreview, $this->generatorCalls);
    }

    /**
     * F9: Rueckwirkend nur ab Anfang des laufenden Monats — vergangene Touren
     * verfaelschen Statistik und Aktivitaetswert.
     */
    public function testPersistRejectsFromBeforeCurrentMonth(): void
    {
        $client = $this->client();
        $cycle = $this->cycle('hamburg');
        $ridesBefore = $this->countRides();

        $crawler = $this->preview($client, 'hamburg', $cycle);
        $callsAfterPreview = $this->generatorCalls;

        $form = $crawler->filter('form[action*="execute-persist"]')->form();
        $form['fromDate']->setValue((string) (new \DateTime('first day of last month midnight'))->getTimestamp());
        $client->submit($form);

        $this->assertResponseRedirects(sprintf('/hamburg/cycles/%d/execute', $cycle->getId()));
        self::assertSame($callsAfterPreview, $this->generatorCalls);
        self::assertSame($ridesBefore, $this->countRides());
    }

    /**
     * F9: Der Vorschau-Schritt validiert ueber das Formular dieselben Grenzen.
     */
    public function testPreviewRejectsPeriodBeyondLimits(): void
    {
        $client = $this->client();
        $cycle = $this->cycle('hamburg');

        $crawler = $client->request('GET', sprintf('/hamburg/cycles/%d/execute', $cycle->getId()));
        $form = $crawler->selectButton('Weiter zur Vorschau')->form();
        $values = $form->getPhpValues();
        $formName = array_key_first($values);
        $values[$formName]['fromDate'] = '1970-01-02';
        $values[$formName]['untilDate'] = '2100-01-01';

        $client->request('POST', $form->getUri(), $values);

        $this->assertResponseIsSuccessful();
        self::assertSame(0, $this->generatorCalls);
        self::assertCount(0, $client->getCrawler()->filter('form[action*="execute-persist"]'));
    }

    /**
     * F9: Das Token war fuer alle Zyklen dasselbe. Jetzt gilt es nur fuer den
     * Zyklus, dessen Vorschau es ausgestellt hat.
     */
    public function testPersistTokenIsBoundToCycle(): void
    {
        $client = $this->client();
        $hamburg = $this->cycle('hamburg');
        $berlin = $this->cycle('berlin');
        self::assertNotSame($hamburg->getId(), $berlin->getId());

        $crawler = $this->preview($client, 'hamburg', $hamburg);
        $callsAfterPreview = $this->generatorCalls;

        $values = $crawler->filter('form[action*="execute-persist"]')->form()->getPhpValues();

        $client->request('POST', sprintf('/berlin/cycles/%d/execute-persist', $berlin->getId()), $values);

        $this->assertResponseRedirects(sprintf('/berlin/cycles/%d/execute', $berlin->getId()));
        self::assertSame($callsAfterPreview, $this->generatorCalls);
    }

    /**
     * F9: Ohne Drossel liess sich das Ganze fuer jede Stadt beliebig oft wiederholen.
     */
    public function testExecuteIsRateLimitedPerUser(): void
    {
        $client = $this->client();
        $cycle = $this->cycle('hamburg');

        $crawler = $this->preview($client, 'hamburg', $cycle);
        $persistForm = $crawler->filter('form[action*="execute-persist"]')->form();

        // Eimer leeren, ohne den Generator zu bemuehen.
        while ($this->limiter()->consume()->isAccepted()) {
        }

        $callsBefore = $this->generatorCalls;
        $client->submit($persistForm);

        $this->assertResponseRedirects(sprintf('/hamburg/cycles/%d/execute', $cycle->getId()));
        self::assertSame($callsBefore, $this->generatorCalls);

        $crawler = $client->followRedirect();
        self::assertCount(1, $crawler->filter('.alert-danger'));

        $this->resetLimiter();
    }

    /**
     * Die Meldung zaehlt nur gespeicherte Touren, nicht die an der Validierung
     * gescheiterten, und die Tourenliste bekommt keinen fremden Parameter.
     */
    public function testPersistCountsOnlyStoredRidesAndRedirectsToTheRideList(): void
    {
        $client = $this->client();
        $cycle = $this->cycle('hamburg');
        $em = static::getContainer()->get('doctrine')->getManager();

        $newRide = static fn (string $title, string $dateTime): Ride => (new Ride())
            ->setTitle($title)
            ->setDateTime(new \DateTime($dateTime));

        // An diesem Tag gibt es schon eine Tour, die zweite faellt durch die Validierung.
        $existing = $newRide('Zaehlprobe vorhanden', '2032-03-01 19:00')
            ->setCity($cycle->getCity())
            ->setCreatedAt(new \DateTime());
        $em->persist($existing);
        $em->flush();

        $this->generatorResponse = static::getContainer()->get('serializer')->serialize([
            $newRide('Zaehlprobe neu', '2032-03-08 19:00'),
            $newRide('Zaehlprobe doppelt', '2032-03-01 19:00'),
        ], 'json', ['groups' => ['api-write'], 'skip_null_values' => true]);

        try {
            $crawler = $this->preview($client, 'hamburg', $cycle);
            $client->submit($crawler->filter('form[action*="execute-persist"]')->form());

            $this->assertResponseRedirects('/hamburg/list');
            $crawler = $client->followRedirect();
            self::assertSame('Es wurden 1 Touren automatisch angelegt.', trim($crawler->filter('.alert-success')->text()));

            $repository = static::getContainer()->get('doctrine')->getRepository(Ride::class);
            self::assertSame(1, $repository->count(['title' => 'Zaehlprobe neu']));
            self::assertSame(0, $repository->count(['title' => 'Zaehlprobe doppelt']));
        } finally {
            static::getContainer()->get('doctrine')->getConnection()
                ->executeStatement("DELETE FROM ride WHERE title LIKE 'Zaehlprobe %'");
        }
    }

    public function testGeneratedRidesNameTheAccount(): void
    {
        $client = $this->client();
        $cycle = $this->cycle('hamburg');
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->getConnection()->beginTransaction();

        try {
            $title = 'Erzeugt ' . bin2hex(random_bytes(4));
            $form = $this->preview($client, 'hamburg', $cycle)->filter('form[action*="execute-persist"]')->form();
            $this->generatorResponse = (string) json_encode([['title' => $title, 'dateTime' => '2031-05-07 17:00:00'], ['title' => $title]]);
            $client->submit($form);

            $em->clear();
            // Die zweite Tour der Antwort hat kein Datum und wird uebergangen.
            $rides = $em->getRepository(Ride::class)->findBy(['title' => $title]);
            self::assertCount(1, $rides);
            self::assertSame(self::USER, $rides[0]->getUser()?->getEmail());
        } finally {
            $em->getConnection()->rollBack();
        }
    }
}
