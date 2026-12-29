<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Track;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\LimiterInterface;

/**
 * Review zu Fund G1: Zuschneiden und Zeitverschieben lesen bei jedem Absenden die ganze
 * GPX-Datei. Ohne Begrenzer ließ sich das mit dem eigenen Konto beliebig oft auslösen.
 */
final class TrackEditRateLimitTest extends WebTestCase
{
    private KernelBrowser $client;
    private Track $track;
    private LimiterInterface $limiter;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        /** @var EntityManagerInterface $em */
        $em = $this->client->getContainer()->get('doctrine')->getManager();

        $track = $em->getRepository(Track::class)->createQueryBuilder('t')
            ->join('t.user', 'u')
            ->where('u.email = :email')
            ->andWhere('t.deleted = false')
            // Nur Fixture-Tracks mit Start- und Endzeit: Andere Tests (etwa TrackAnalysisViewTest)
            // legen Tracks ohne Zeiten an, auf denen die Formularseiten mit 500 enden. Ohne
            // Bedingung und Sortierung hing der Test von der Reihenfolge der Suite ab.
            ->andWhere('t.startDateTime IS NOT NULL')
            ->andWhere('t.endDateTime IS NOT NULL')
            ->setParameter('email', 'testuser@criticalmass.in')
            ->orderBy('t.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        self::assertInstanceOf(Track::class, $track, 'Fixtures enthalten keinen Track von testuser.');
        $this->track = $track;

        $user = $track->getUser();
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user, 'user');

        $this->limiter = $this->client->getContainer()->get('limiter.track_edit')->create('user-' . $user->getId());
        $this->limiter->reset();
    }

    protected function tearDown(): void
    {
        $this->limiter->reset();

        parent::tearDown();
    }

    public function testRangeIsAcceptedWhileTokensAreLeft(): void
    {
        $this->client->request('POST', sprintf('/track/range/%d', $this->track->getId()));

        self::assertResponseRedirects();
    }

    public function testRangeIsThrottled(): void
    {
        $this->drain();

        $this->client->request('POST', sprintf('/track/range/%d', $this->track->getId()));

        self::assertResponseStatusCodeSame(429);
    }

    public function testTimeShiftIsThrottled(): void
    {
        $this->drain();

        $this->client->request('POST', sprintf('/track/time/%d', $this->track->getId()));

        self::assertResponseStatusCodeSame(429);
    }

    public function testViewingTheFormsCostsNoToken(): void
    {
        $this->drain();

        $this->client->request('GET', sprintf('/track/time/%d', $this->track->getId()));

        self::assertResponseIsSuccessful();
    }

    private function drain(): void
    {
        while ($this->limiter->consume()->isAccepted()) {
        }
    }
}
