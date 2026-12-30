<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\RateLimit\ClientNetwork;
use App\Criticalmass\Captcha\CaptchaInterface;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\Track;
use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

class RideEstimateControllerTest extends AbstractControllerTestCase
{
    private function getFirstRideForCity(string $citySlug): ?Ride
    {
        $em = static::getContainer()->get('doctrine')->getManager();

        return $em->getRepository(Ride::class)
            ->createQueryBuilder('r')
            ->join('r.city', 'c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :citySlug')
            ->setParameter('citySlug', $citySlug)
            ->orderBy('r.dateTime', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    private function buildRideUrl(Ride $ride): string
    {
        return sprintf('/%s/%s', $ride->getCity()->getMainSlugString(), $ride->getDateTime()->format('Y-m-d'));
    }

    public function testAnonymousEstimatePageAccessible(): void
    {
        $client = static::createClient();

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');

        $client->request('GET', $this->buildRideUrl($ride) . '/anonymousestimate');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
    }

    public function testAddEstimateRedirectsWithoutLogin(): void
    {
        $client = static::createClient();

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');

        $client->request('POST', $this->buildRideUrl($ride) . '/addestimate');

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    /** @return list<RideEstimate> */
    private function findParticipantEstimates(Ride $ride, User $user): array
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return $em->getRepository(RideEstimate::class)
            ->createQueryBuilder('e')
            ->where('e.ride = :ride')
            ->andWhere('e.user = :user')
            ->andWhere('e.track IS NULL')
            ->andWhere('e.estimatedDistance IS NULL')
            ->andWhere('e.estimatedDuration IS NULL')
            ->andWhere('e.estimatedParticipants IS NOT NULL')
            ->setParameter('ride', $ride->getId())
            ->setParameter('user', $user->getId())
            ->getQuery()
            ->getResult();
    }

    private function submitEstimate(KernelBrowser $client, Ride $ride, int $participants, string $route = 'anonymousestimate'): void
    {
        $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/anonymousestimate');
        $this->assertEquals(200, $client->getResponse()->getStatusCode());

        $form = $crawler->filter('form[name="ride_estimate"]')->form();
        $values = $form->getPhpValues();
        $values['ride_estimate']['estimatedParticipants'] = (string) $participants;

        $client->request('POST', $this->buildRideUrl($ride) . '/' . $route, $values);

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testRepeatedEstimateUpdatesExistingEstimate(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');
        $user = $this->getUser('testuser@criticalmass.in');

        $before = count($this->findParticipantEstimates($ride, $user));

        $this->submitEstimate($client, $ride, 1234, 'addestimate');
        $this->submitEstimate($client, $ride, 2345, 'anonymousestimate');
        $this->submitEstimate($client, $ride, 3456, 'addestimate');

        $estimates = $this->findParticipantEstimates($ride, $user);

        $this->assertCount(max($before, 1), $estimates);

        $values = array_map(static fn (RideEstimate $estimate): ?int => $estimate->getEstimatedParticipants(), $estimates);
        $this->assertContains(3456, $values);
        $this->assertNotContains(1234, $values);
        $this->assertNotContains(2345, $values);
    }

    public function testEmptyEstimateIsNotStored(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $ride = $this->getFirstRideForCity('hamburg');
        $repository = static::getContainer()->get('doctrine')->getRepository(RideEstimate::class);
        $before = $repository->count([]);

        $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/anonymousestimate');
        $values = $crawler->filter('form[name="ride_estimate"]')->form()->getPhpValues();
        $values['ride_estimate']['estimatedParticipants'] = '';

        foreach (['addestimate', 'anonymousestimate'] as $route) {
            $client->request('POST', $this->buildRideUrl($ride) . '/' . $route, $values);
            self::assertLessThan(500, $client->getResponse()->getStatusCode());
        }

        self::assertSame($before, static::getContainer()->get('doctrine')->getRepository(RideEstimate::class)->count([]));
    }

    public function testTimelineSkipsEstimatesWithoutParticipants(): void
    {
        static::createClient();
        $em = static::getContainer()->get('doctrine')->getManager();
        $estimate = (new RideEstimate())
            ->setRide($this->getFirstRideForCity('hamburg'))
            ->setUser($this->getUser('testuser@criticalmass.in'))
            ->setDateTime(new \DateTime());
        $em->persist($estimate);
        $em->flush();

        try {
            $found = $em->getRepository(RideEstimate::class)->findForTimelineRideParticipationEstimateCollector();
            self::assertNotContains($estimate, $found);
        } finally {
            $em->remove($estimate);
            $em->flush();
        }
    }

    public function testEstimateDoesNotOverwriteTrackEstimate(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'cyclist@criticalmass.in');

        $em = static::getContainer()->get('doctrine')->getManager();

        $ride = $this->getFirstRideForCity('berlin');
        $this->assertNotNull($ride, 'Berlin ride fixture should exist');
        $user = $this->getUser('cyclist@criticalmass.in');

        // OneToOne: nur ein Track ohne eigene Schaetzung darf eine neue bekommen
        $track = $em->getRepository(Track::class)
            ->createQueryBuilder('t')
            ->leftJoin('t.rideEstimate', 're')
            ->where('re.id IS NULL')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        $trackEstimate = (new RideEstimate())
            ->setRide($em->getReference(Ride::class, $ride->getId()))
            ->setUser($em->getReference(User::class, $user->getId()))
            ->setTrack($track)
            ->setEstimatedDistance(12.5)
            ->setEstimatedDuration(1.5)
            ->setSource('test');
        $em->persist($trackEstimate);
        $em->flush();
        $trackEstimateId = $trackEstimate->getId();

        $this->submitEstimate($client, $ride, 4321, 'addestimate');

        $em->clear();
        $reloadedTrackEstimate = $em->getRepository(RideEstimate::class)->find($trackEstimateId);
        $this->assertNotNull($reloadedTrackEstimate);
        $this->assertNull($reloadedTrackEstimate->getEstimatedParticipants());
        $this->assertEquals(12.5, $reloadedTrackEstimate->getEstimatedDistance());

        $values = array_map(
            static fn (RideEstimate $estimate): ?int => $estimate->getEstimatedParticipants(),
            $this->findParticipantEstimates($ride, $user)
        );
        $this->assertContains(4321, $values);
    }

    private function countGuestEstimates(Ride $ride): int
    {
        $em = static::getContainer()->get('doctrine')->getManager();
        $em->clear();

        return (int) $em->getRepository(RideEstimate::class)
            ->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->where('e.ride = :ride')
            ->andWhere('e.user IS NULL')
            ->setParameter('ride', $ride->getId())
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function resetGuestLimiters(Ride $ride, string $ipKey = '127.0.0.1'): void
    {
        $this->guestLimiter($ipKey)->reset();
        $this->guestRideLimiter($ride, $ipKey)->reset();
        $this->guestAttemptLimiter($ipKey)->reset();
        $this->guestRideTotalLimiter($ride)->reset();
        $this->guestRideWideLimiter($ride, $ipKey)->reset();
    }

    private function guestRideWideLimiter(Ride $ride, string $ip): LimiterInterface
    {
        /** @var RateLimiterFactoryInterface $wide */
        $wide = static::getContainer()->get('limiter.ride_estimate_guest_ride_wide');

        return $wide->create(sprintf('ip-%s-ride-%d', ClientNetwork::wideFromIp(explode('/', $ip)[0]), $ride->getId()));
    }

    private function guestAttemptLimiter(string $ipKey): LimiterInterface
    {
        /** @var RateLimiterFactoryInterface $attempts */
        $attempts = static::getContainer()->get('limiter.ride_estimate_guest_attempt');

        return $attempts->create($ipKey);
    }

    private function guestRideTotalLimiter(Ride $ride): LimiterInterface
    {
        /** @var RateLimiterFactoryInterface $total */
        $total = static::getContainer()->get('limiter.ride_estimate_guest_ride_total');

        return $total->create(sprintf('ride-%d', $ride->getId()));
    }

    /**
     * Ersetzt das Captcha, das sonst den Captcha-Server fragen wuerde. Ohne
     * disableReboot() baute die naechste Anfrage den Container neu.
     *
     * @return CaptchaInterface&object{checks: int}
     */
    private function stubCaptcha(KernelBrowser $client, bool $solved = true): CaptchaInterface
    {
        $client->disableReboot();

        $captcha = new class($solved) implements CaptchaInterface {
            public int $checks = 0;

            public function __construct(private readonly bool $solved)
            {
            }

            public function checkCaptcha(Request $request): bool
            {
                ++$this->checks;

                return $this->solved;
            }
        };

        static::getContainer()->set(CaptchaInterface::class, $captcha);

        return $captcha;
    }

    private function guestLimiter(string $ipKey): LimiterInterface
    {
        /** @var RateLimiterFactoryInterface $perIp */
        $perIp = static::getContainer()->get('limiter.ride_estimate_guest');

        return $perIp->create('ip-' . $ipKey);
    }

    private function guestRideLimiter(Ride $ride, string $ipKey): LimiterInterface
    {
        /** @var RateLimiterFactoryInterface $perRide */
        $perRide = static::getContainer()->get('limiter.ride_estimate_guest_ride');

        return $perRide->create(sprintf('ip-%s-ride-%d', $ipKey, $ride->getId()));
    }

    private function postGuestEstimate(KernelBrowser $client, Ride $ride, string $participants, string $ip = '127.0.0.1'): void
    {
        $server = ['REMOTE_ADDR' => $ip];
        $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/anonymousestimate', [], [], $server);
        $values = $crawler->filter('form[name="ride_estimate"]')->form()->getPhpValues();
        $values['ride_estimate']['estimatedParticipants'] = $participants;

        $client->request('POST', $this->buildRideUrl($ride) . '/anonymousestimate', $values, [], $server);
    }

    /**
     * F12: Gaeste konnten dieselbe Tour in einer Schleife mit Schaetzungen
     * fluten und so ihren Mittelwert beliebig verschieben.
     */
    public function testGuestEstimatesAreThrottledPerRide(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client);
        $ride = $this->getFirstRideForCity('kiel') ?? $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);
        $this->resetGuestLimiters($ride);

        $before = $this->countGuestEstimates($ride);

        for ($i = 0; $i < 5; ++$i) {
            $this->postGuestEstimate($client, $ride, '500');
            $this->assertEquals(302, $client->getResponse()->getStatusCode());
        }

        // Drei je Tag, weil sich Gaeste hinter NAT oder im selben WLAN eine Adresse teilen.
        $this->assertSame($before + 3, $this->countGuestEstimates($ride));

        $this->resetGuestLimiters($ride);
    }

    /**
     * F12: Ein IPv6-Anschluss hat ein ganzes /64. Mit der vollen Adresse als
     * Schluessel bekam jede neue Adresse daraus einen frischen Eimer.
     */
    public function testGuestEstimatesFromOneIpv6PrefixShareTheLimit(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client);
        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);
        $prefixKey = '2001:db8:1:2::/64';
        $this->resetGuestLimiters($ride, $prefixKey);

        $before = $this->countGuestEstimates($ride);

        for ($i = 1; $i <= 6; ++$i) {
            $this->postGuestEstimate($client, $ride, '500', sprintf('2001:db8:1:2:%x::%x', $i, $i));
            $this->assertEquals(302, $client->getResponse()->getStatusCode());
        }

        $this->assertSame($before + 3, $this->countGuestEstimates($ride));
        $this->resetGuestLimiters($ride, $prefixKey);
    }

    /**
     * F12: Lehnte der Stundeneimer ab, war die Tagesmarke der Tour trotzdem
     * verbraucht, obwohl nichts gespeichert wurde.
     */
    public function testHourlyRejectionDoesNotUseUpTheRideToken(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client);
        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);
        $this->resetGuestLimiters($ride);

        $hourly = $this->guestLimiter('127.0.0.1');

        while ($hourly->consume()->isAccepted()) {
        }

        $before = $this->countGuestEstimates($ride);
        $this->postGuestEstimate($client, $ride, '500');
        $this->assertEquals(302, $client->getResponse()->getStatusCode());
        $this->assertSame($before, $this->countGuestEstimates($ride));

        $this->assertSame(3, $this->guestRideLimiter($ride, '127.0.0.1')->consume(0)->getRemainingTokens());
        $this->resetGuestLimiters($ride);
    }

    /**
     * F12: Werte ueber dem smallint endeten mit 500; jetzt lehnt das Formular
     * alles ueber der Obergrenze ab.
     */
    public function testGuestEstimateAboveLimitIsRejectedWithoutServerError(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client);
        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);
        $this->resetGuestLimiters($ride);

        $before = $this->countGuestEstimates($ride);

        foreach (['32768', '999999', '30001', 'abc'] as $value) {
            $this->postGuestEstimate($client, $ride, $value);
            $this->assertEquals(200, $client->getResponse()->getStatusCode(), sprintf('Wert %s', $value));
        }

        $this->assertSame($before, $this->countGuestEstimates($ride));
        $this->resetGuestLimiters($ride);
    }

    public function testGuestEstimatesShareATotalLimitPerRide(): void
    {
        $client = static::createClient();
        $captcha = $this->stubCaptcha($client);
        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);
        $this->resetGuestLimiters($ride);
        $this->resetGuestLimiters($ride, '192.0.2.7');
        $this->guestRideTotalLimiter($ride)->consume(199);

        $before = $this->countGuestEstimates($ride);

        $this->postGuestEstimate($client, $ride, '500');
        $this->assertEquals(302, $client->getResponse()->getStatusCode());
        $this->postGuestEstimate($client, $ride, '500', '192.0.2.7');
        $this->assertEquals(302, $client->getResponse()->getStatusCode());

        $this->assertSame($before + 1, $this->countGuestEstimates($ride));
        $this->assertSame(1, $captcha->checks);
        // Die abgelehnte Abgabe kostet den zweiten Gast nichts.
        $this->assertSame(3, $this->guestRideLimiter($ride, '192.0.2.7')->consume(0)->getRemainingTokens());

        // Konten sind von der Grenze nicht betroffen.
        $this->loginAs($client, 'testuser@criticalmass.in');
        $this->submitEstimate($client, $ride, 777, 'anonymousestimate');
        $user = $this->getUser('testuser@criticalmass.in');
        $this->assertContains(777, array_map(
            static fn (RideEstimate $estimate): ?int => $estimate->getEstimatedParticipants(),
            $this->findParticipantEstimates($ride, $user)
        ));
        $this->assertSame(1, $captcha->checks);

        $this->resetGuestLimiters($ride);
    }

    public function testGuestEstimateNeedsASolvedCaptcha(): void
    {
        $client = static::createClient();
        $captcha = $this->stubCaptcha($client, solved: false);
        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);
        $this->resetGuestLimiters($ride);

        $before = $this->countGuestEstimates($ride);

        $this->postGuestEstimate($client, $ride, '432');

        $this->assertEquals(200, $client->getResponse()->getStatusCode());
        $this->assertSame(1, $captcha->checks);
        $this->assertSame($before, $this->countGuestEstimates($ride));
        // Die Eingabe bleibt stehen, die Tagesmarke auch.
        $this->assertSame('432', $client->getCrawler()->filter('#ride_estimate_estimatedParticipants')->attr('value'));
        $this->assertSame(3, $this->guestRideLimiter($ride, '127.0.0.1')->consume(0)->getRemainingTokens());

        $this->guestAttemptLimiter('127.0.0.1')->consume(19);
        $this->postGuestEstimate($client, $ride, '432');
        $this->assertEquals(429, $client->getResponse()->getStatusCode());
        $this->assertSame(1, $captcha->checks);

        $this->resetGuestLimiters($ride);
    }

    public function testGuestEstimateIsMarkedAsGuest(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client);
        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);
        $this->resetGuestLimiters($ride);

        $this->postGuestEstimate($client, $ride, '611');

        $em = static::getContainer()->get('doctrine')->getManager();
        $estimate = $em->getRepository(RideEstimate::class)->findOneBy(['ride' => $ride->getId(), 'estimatedParticipants' => 611], ['id' => 'DESC']);
        $this->assertNotNull($estimate);
        $this->assertSame(RideEstimate::SOURCE_GUEST, $estimate->getSource());
        $this->assertSame(0.5, $estimate->getWeight());

        $this->resetGuestLimiters($ride);
    }

    public function testOnlyGuestsSeeTheCaptcha(): void
    {
        $client = static::createClient();
        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);

        $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/anonymousestimate');
        $this->assertCount(1, $crawler->filter('form[name="ride_estimate"] [data-captcha]'));

        $this->loginAs($client, 'testuser@criticalmass.in');
        $crawler = $client->request('GET', $this->buildRideUrl($ride) . '/anonymousestimate');
        $this->assertCount(0, $crawler->filter('[data-captcha]'));
    }

    public function testAWideNetworkCannotFillTheLimitOfARide(): void
    {
        $client = static::createClient();
        $this->stubCaptcha($client);
        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride);
        $addresses = array_map(static fn (int $i): string => '192.0.2.' . $i, range(1, 8));

        foreach ([...$addresses, '198.51.100.1'] as $ip) {
            $this->resetGuestLimiters($ride, $ip);
        }

        $before = $this->countGuestEstimates($ride);

        // Drei je Adresse waeren 24, das Netz bekommt 20.
        foreach ($addresses as $ip) {
            for ($i = 0; $i < 3; ++$i) {
                $this->postGuestEstimate($client, $ride, '500', $ip);
            }
        }

        $this->assertSame($before + 20, $this->countGuestEstimates($ride));
        // Eine Absage kostet den Gast seine eigene Marke nicht.
        $this->assertSame(3, $this->guestRideLimiter($ride, '192.0.2.8')->consume(0)->getRemainingTokens());

        $this->postGuestEstimate($client, $ride, '500', '198.51.100.1');
        $this->assertSame($before + 21, $this->countGuestEstimates($ride));

        foreach ([...$addresses, '198.51.100.1'] as $ip) {
            $this->resetGuestLimiters($ride, $ip);
        }
    }
}
