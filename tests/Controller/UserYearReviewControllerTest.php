<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Participation;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;

class UserYearReviewControllerTest extends AbstractControllerTestCase
{
    private const string TESTUSER = 'testuser@criticalmass.in';
    private const string CYCLIST = 'cyclist@criticalmass.in';

    private function doctrine(): ManagerRegistry
    {
        return static::getContainer()->get(ManagerRegistry::class);
    }

    private function user(string $email): User
    {
        $user = $this->doctrine()->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    /** Ein sichtbarer Track des Nutzers in einer bestimmten Stadt. */
    private function visibleTrack(string $email, string $cityName): Track
    {
        foreach ($this->doctrine()->getRepository(Track::class)->findBy(['user' => $this->user($email), 'enabled' => true, 'deleted' => false]) as $track) {
            if ($cityName === $track->getRide()?->getCity()?->getCity()) {
                return $track;
            }
        }

        self::fail(sprintf('Die Fixtures brauchen einen Track von %s in %s.', $email, $cityName));
    }

    private function localYear(Ride $ride): int
    {
        return (int) (clone $ride->getDateTime())->setTimezone(new \DateTimeZone($ride->getCity()->getTimezone()))->format('Y');
    }

    public function testGuestsMustLogIn(): void
    {
        $client = static::createClient();
        $client->request('GET', '/profile/jahr/2026');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testTheShortcutLeadsToAYearOfTheUser(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::TESTUSER);

        $client->request('GET', '/profile/jahr');

        self::assertResponseRedirects();
        self::assertMatchesRegularExpression('#^/profile/jahr/\d{4}$#', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testTracksAndTheirCityAreCounted(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::TESTUSER);
        $track = $this->visibleTrack(self::TESTUSER, 'Hamburg');
        $ride = $track->getRide();

        $crawler = $client->request('GET', sprintf('/profile/jahr/%d', $this->localYear($ride)));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        self::assertStringContainsString('Hamburg', $crawler->filter('#user-year-review-cities')->text());
        self::assertStringContainsString('Track', $crawler->filter('#user-year-review-numbers')->text());
        self::assertSelectorExists(sprintf('#user-year-review-rides a[href$="%s"]', $ride->getDateTime()->format('Y-m-d')));
    }

    public function testAConfirmedParticipationCountsItsCity(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::CYCLIST);
        $berlinRide = $this->visibleTrack(self::TESTUSER, 'Berlin')->getRide();
        $manager = $this->doctrine()->getManager();

        $participation = (new Participation())
            ->setUser($this->user(self::CYCLIST))
            ->setRide($berlinRide)
            ->setGoingYes(true)
            ->setGoingMaybe(false)
            ->setGoingNo(false);
        $manager->persist($participation);
        $manager->flush();
        $participationId = $participation->getId();

        try {
            $crawler = $client->request('GET', sprintf('/profile/jahr/%d', $this->localYear($berlinRide)));

            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Berlin', $crawler->filter('#user-year-review-cities')->text());
        } finally {
            $manager = $this->doctrine()->getManager();
            $manager->remove($manager->find(Participation::class, $participationId));
            $manager->flush();
        }
    }

    public function testOtherUsersDataStaysOut(): void
    {
        // Das Admin-Konto hat in den Fixtures weder Teilnahmen noch Tracks noch Fotos.
        $client = static::createClient();
        $this->loginAs($client, 'admin@criticalmass.in');
        $hamburgRide = $this->visibleTrack(self::TESTUSER, 'Hamburg')->getRide();

        $client->request('GET', sprintf('/profile/jahr/%d', $this->localYear($hamburgRide)));

        self::assertResponseStatusCodeSame(404);
    }

    public function testAYearWithoutAnythingIsNotFound(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::TESTUSER);

        $client->request('GET', '/profile/jahr/1999');

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheProfilePageLinksTheReview(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::TESTUSER);

        $client->request('GET', '/profile/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#user-year-review-link[href="/profile/jahr"]');
    }

    public function testTheShareImageIsOnlyForTheUserThemself(): void
    {
        $client = static::createClient();
        $year = $this->localYear($this->visibleTrack(self::TESTUSER, 'Hamburg')->getRide());
        $path = sprintf('/profile/jahr/%d.png', $year);

        $client->request('GET', $path);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        $this->loginAs($client, self::TESTUSER);
        $client->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        $cacheControl = (string) $client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);

        $size = getimagesizefromstring((string) $client->getResponse()->getContent());
        self::assertSame([1080, 1350], [$size[0], $size[1]]);
    }

    public function testTheReviewPageOffersTheImage(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::TESTUSER);
        $year = $this->localYear($this->visibleTrack(self::TESTUSER, 'Hamburg')->getRide());

        $client->request('GET', sprintf('/profile/jahr/%d', $year));

        self::assertSelectorExists(sprintf('#user-year-review-image img[src="/profile/jahr/%d.png"]', $year));
    }

    public function testAnotherUserGetsNoImageForAYearWithoutOwnData(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'admin@criticalmass.in');
        $year = $this->localYear($this->visibleTrack(self::TESTUSER, 'Hamburg')->getRide());

        $client->request('GET', sprintf('/profile/jahr/%d.png', $year));

        self::assertResponseStatusCodeSame(404);
    }
}
