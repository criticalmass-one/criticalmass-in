<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Participation\Calculator\RideParticipationCalculatorInterface;
use App\Entity\Participation;
use App\Entity\Ride;
use App\Entity\User;
use App\Repository\ParticipationRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

class ParticipationControllerTest extends AbstractControllerTestCase
{
    /** @var list<int> */
    private array $createdRideIds = [];

    protected function tearDown(): void
    {
        // Die Suite teilt sich eine Datenbank; andere Tests suchen die juengste Hamburger Tour.
        $connection = static::getContainer()->get('doctrine')->getConnection();

        foreach ($this->createdRideIds as $rideId) {
            $connection->executeStatement('DELETE FROM participation WHERE ride_id = ?', [$rideId]);
            $connection->executeStatement('DELETE FROM ride WHERE id = ?', [$rideId]);
        }

        $this->createdRideIds = [];

        parent::tearDown();
    }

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
        return sprintf('/%s/%s', $ride->getCity()->getMainSlugString(), $ride->getSlug() ?? $ride->getDateTime()->format('Y-m-d'));
    }

    public function testParticipationRedirectsWithoutLogin(): void
    {
        $client = static::createClient();

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');

        $client->request('POST', $this->buildRideUrl($ride) . '/participation/yes', [
            '_token' => 'dummy',
        ]);

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    public function testParticipationWithLoginRedirectsToRide(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $ride = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($ride, 'Hamburg ride fixture should exist');

        $tokenId = 'participation_' . $ride->getId();
        $tokenValue = 'test_csrf_token';

        // Store CSRF token directly in session via an initial request
        $client->request('GET', $this->buildRideUrl($ride));
        $session = $client->getRequest()->getSession();
        $session->set('_csrf/' . $tokenId, $tokenValue);
        $session->save();

        $client->request('POST', $this->buildRideUrl($ride) . '/participation/yes', [
            '_token' => $tokenValue,
        ]);

        $this->assertEquals(302, $client->getResponse()->getStatusCode());
    }

    private function postParticipation(KernelBrowser $client, Ride $ride, string $status, int $expectedStatusCode = 302): void
    {
        $client->request('GET', $this->buildRideUrl($ride));
        $session = $client->getRequest()->getSession();
        $session->set('_csrf/participation_' . $ride->getId(), 'test_csrf_token');
        $session->save();

        $client->request('POST', $this->buildRideUrl($ride) . '/participation/' . $status, ['_token' => 'test_csrf_token']);
        $this->assertEquals($expectedStatusCode, $client->getResponse()->getStatusCode());
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function createRide(bool $enabled = true, ?\DateTime $dateTime = null): Ride
    {
        // Zu einem vorgegebenen Tag kann es schon eine Hamburger Tour geben, dann braucht es einen Slug.
        $slug = null === $dateTime ? null : 'teilnahmetest-' . uniqid();
        $hamburgRide = $this->getFirstRideForCity('hamburg');
        $this->assertNotNull($hamburgRide);
        $city = $hamburgRide->getCity();

        // Eigener Tag je Tour, damit die Adresse eindeutig ist.
        $dateTime ??= new \DateTime(sprintf('2031-01-01 +%d days 18:00', random_int(0, 3000)));
        $ride = (new Ride())->setCity($city)->setTitle('Teilnahmetest')->setDateTime($dateTime)->setEnabled($enabled)->setSlug($slug);
        $this->em()->persist($ride);
        $this->em()->flush();
        $this->createdRideIds[] = (int) $ride->getId();

        return $ride;
    }

    /** @return list<Participation> */
    private function participationsOf(Ride $ride): array
    {
        $this->em()->clear();

        return $this->em()->getRepository(Participation::class)->findBy(['ride' => $ride->getId()], ['id' => 'ASC']);
    }

    public function testRepeatedParticipationKeepsOneRow(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $ride = $this->createRide();

        $this->postParticipation($client, $ride, 'yes');
        $this->postParticipation($client, $ride, 'maybe');

        $participations = $this->participationsOf($ride);
        $this->assertCount(1, $participations);
        $this->assertTrue($participations[0]->getGoingMaybe());
        $storedRide = $participations[0]->getRide();
        $this->assertNotNull($storedRide);
        $this->assertSame(1, $storedRide->getParticipationsNumberMaybe());
        $this->assertSame(0, $storedRide->getParticipationsNumberYes());
    }

    public function testMarkedDuplicatesAreIgnored(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $ride = $this->createRide();
        $user = $this->getUser('testuser@criticalmass.in');

        $duplicate = (new Participation())
            ->setRide($this->em()->getReference(Ride::class, $ride->getId()))
            ->setUser($this->em()->getReference(User::class, $user->getId()))
            ->setGoingYes(true)->setGoingMaybe(false)->setGoingNo(false)
            ->setDuplicate(true);
        $this->em()->persist($duplicate);
        $this->em()->flush();

        $this->postParticipation($client, $ride, 'yes');

        $participations = $this->participationsOf($ride);
        $this->assertCount(2, $participations);
        $this->assertTrue($participations[0]->isDuplicate());
        $this->assertFalse($participations[1]->isDuplicate());
        $this->assertSame(1, $participations[1]->getRide()?->getParticipationsNumberYes());

        $listed = static::getContainer()->get(ParticipationRepository::class)->findByUser($participations[1]->getUser());
        $ids = array_map(static fn (Participation $participation): ?int => $participation->getId(), $listed);
        $this->assertContains($participations[1]->getId(), $ids);
        $this->assertNotContains($participations[0]->getId(), $ids);
    }

    public function testDatabaseRejectsASecondParticipation(): void
    {
        static::createClient();
        $ride = $this->createRide();
        $user = $this->getUser('testuser@criticalmass.in');

        $this->expectException(UniqueConstraintViolationException::class);

        foreach ([1, 2] as $ignored) {
            $this->em()->persist((new Participation())
                ->setRide($this->em()->getReference(Ride::class, $ride->getId()))
                ->setUser($this->em()->getReference(User::class, $user->getId())));
        }

        $this->em()->flush();
    }

    /** Hat jemand anders die Zaehler inzwischen geaendert, gilt trotzdem die neue Zaehlung. */
    public function testCountersReplaceAStaleValue(): void
    {
        static::createClient();
        $rideId = $this->createRide()->getId();
        $ride = $this->em()->find(Ride::class, $rideId);
        self::assertSame(0, $ride?->getParticipationsNumberYes());
        $this->em()->getConnection()->executeStatement('UPDATE ride SET participationsnumberyes = 7 WHERE id = ?', [$rideId]);

        static::getContainer()->get(RideParticipationCalculatorInterface::class)->setRide($ride)->calculate();

        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT participationsnumberyes FROM ride WHERE id = ?', [$rideId]));
    }

    /**
     * Ein zweites UPDATE derselben Zeile in einer Transaktion sperrt das Konto der Tour mit
     * und fuehrte bei gleichzeitigen Antworten zu Deadlocks.
     */
    public function testCountersAreWrittenWithASingleUpdate(): void
    {
        static::createClient();
        $ride = $this->createRide();
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => 'testuser@criticalmass.in']);
        self::assertInstanceOf(User::class, $user);
        $this->em()->persist((new Participation())->setRide($ride)->setUser($user)->setGoingYes(true)->setGoingMaybe(false)->setGoingNo(false));
        $this->em()->flush();

        $connection = $this->em()->getConnection();
        $connection->beginTransaction();

        try {
            $updates = fn (): int => (int) $connection->fetchOne("SELECT pg_stat_get_xact_tuples_updated('ride'::regclass)");
            $before = $updates();
            static::getContainer()->get(RideParticipationCalculatorInterface::class)->setRide($ride)->calculate();

            self::assertSame(1, $updates() - $before);
            self::assertSame(1, $ride->getParticipationsNumberYes());
        } finally {
            $connection->rollBack();
        }
    }

    public function testDisabledRideAcceptsOnlyCancellations(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $ride = $this->createRide(enabled: false);

        $this->postParticipation($client, $ride, 'yes');
        $this->assertCount(0, $this->participationsOf($ride));

        $this->postParticipation($client, $ride, 'no');
        $participations = $this->participationsOf($ride);
        $this->assertCount(1, $participations);
        $this->assertTrue($participations[0]->getGoingNo());
    }

    /** @param list<string> $offered */
    #[DataProvider('disabledRideAnswers')]
    public function testDisabledRideOffersOnlyCancelling(string $status, array $offered): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $ride = $this->createRide();
        $this->postParticipation($client, $ride, $status);

        $this->em()->find(Ride::class, $ride->getId())?->setEnabled(false);
        $this->em()->flush();

        $crawler = $client->request('GET', $this->buildRideUrl($ride));
        $this->assertResponseIsSuccessful();

        $statuses = $crawler->filter('form[action*="/participation/"]')->each(
            static fn (Crawler $form): string => basename((string) $form->attr('action'))
        );
        $this->assertSame($offered, $statuses);

        $crawler = $client->request('GET', '/profile/participation/list');
        $this->assertResponseIsSuccessful();
        $row = $crawler->filter('tr')->reduce(
            fn (Crawler $row): bool => $row->filter('a[href$="' . $this->buildRideUrl($ride) . '"]')->count() > 0
        );
        $this->assertCount(1, $row);
        $this->assertCount(0, $row->filter('input[name="status"][value="yes"]'));
        $this->assertCount(count($offered), $row->filter('input[name="status"][value="no"]'));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function disabledRideAnswers(): iterable
    {
        yield 'yes' => ['yes', ['no']];
        yield 'maybe' => ['maybe', ['no']];
        yield 'no' => ['no', []];
    }

    public function testParticipationCanBeAddedShortlyAfterTheRide(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $ride = $this->createRide(dateTime: new \DateTime(sprintf('-%d hours', 24 * Ride::PARTICIPATION_DAYS_AFTER_RIDE - 1)));

        $this->assertSame(['yes', 'no'], $this->offeredStatuses($client, $ride));

        $this->postParticipation($client, $ride, 'yes');

        $this->assertCount(1, $this->participationsOf($ride));
    }

    public function testParticipationClosesAfterTheRide(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $ride = $this->createRide(dateTime: new \DateTime(sprintf('-%d hours', 24 * Ride::PARTICIPATION_DAYS_AFTER_RIDE + 1)));

        $this->assertSame([], $this->offeredStatuses($client, $ride));

        $this->postParticipation($client, $ride, 'yes');
        $this->postParticipation($client, $ride, 'maybe');

        $this->assertCount(0, $this->participationsOf($ride));
    }

    public function testExistingParticipationInAnOldRideCanOnlyBeWithdrawn(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $ride = $this->createRide(dateTime: new \DateTime('2025-03-28 18:00'));
        $participation = (new Participation())
            ->setRide($this->em()->getReference(Ride::class, $ride->getId()))
            ->setUser($this->em()->getReference(User::class, $this->getUser('testuser@criticalmass.in')->getId()))
            ->setGoingYes(false)->setGoingMaybe(true)->setGoingNo(false);
        $this->em()->persist($participation);
        $this->em()->flush();

        $this->assertSame(['no'], $this->offeredStatuses($client, $ride));

        $this->updateInProfile($client, $participation, 'yes');
        $this->assertTrue($this->participationsOf($ride)[0]->getGoingMaybe());

        $this->updateInProfile($client, $participation, 'no');
        $this->assertTrue($this->participationsOf($ride)[0]->getGoingNo());
        $this->assertSame([], $this->offeredStatuses($client, $ride));
    }

    /** @return list<string> */
    private function offeredStatuses(KernelBrowser $client, Ride $ride): array
    {
        $crawler = $client->request('GET', $this->buildRideUrl($ride));
        $this->assertResponseIsSuccessful();

        return $crawler->filter('form[action*="/participation/"]')->each(
            static fn (Crawler $form): string => basename((string) $form->attr('action'))
        );
    }

    private function updateInProfile(KernelBrowser $client, Participation $participation, string $status): void
    {
        $session = $client->getRequest()->getSession();
        $session->set('_csrf/participation_update_' . $participation->getId(), 'test_csrf_token');
        $session->save();

        $client->request('POST', sprintf('/profile/participation/%d/update', $participation->getId()), [
            '_token' => 'test_csrf_token',
            'status' => $status,
        ]);
        $this->assertResponseRedirects('/profile/participation/list');
    }

    public function testUnknownStatusIsRejected(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');
        $ride = $this->createRide();

        $this->postParticipation($client, $ride, 'vielleicht', 400);

        $this->assertCount(0, $this->participationsOf($ride));
    }
}
