<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\Track;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class TrackDeleteTest extends WebTestCase
{
    private KernelBrowser $client;
    private Track $track;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em()->getConnection()->beginTransaction();

        $track = $this->em()->getRepository(Track::class)->createQueryBuilder('t')
            ->where('t.user IS NOT NULL')
            ->andWhere('t.ride IS NOT NULL')
            ->andWhere('t.deleted = false')
            ->andWhere('t.enabled = true')
            // Die Trackliste zeigt nur Tracks mit Polyline.
            ->andWhere('SIZE(t.trackPolylines) > 0')
            ->orderBy('t.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        self::assertInstanceOf(Track::class, $track, 'Fixtures enthalten keinen Track.');
        $this->track = $track;

        $user = $track->getUser();
        self::assertInstanceOf(User::class, $user);
        $this->client->loginUser($user, 'user');
    }

    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();

        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return $this->client->getContainer()->get('doctrine')->getManager();
    }

    private function isDeleted(): bool
    {
        return (bool) $this->em()->getConnection()->fetchOne('SELECT deleted FROM track WHERE id = ?', [$this->track->getId()]);
    }

    public function testOwnerDeletesATrackFromTheList(): void
    {
        $url = sprintf('/track/%d/delete', $this->track->getId());

        $crawler = $this->client->request('GET', '/track/list');
        self::assertResponseIsSuccessful();

        $link = $crawler->filter(sprintf('a[href="%s"]', $url));
        self::assertGreaterThan(0, $link->count());

        $this->client->request('POST', $url, ['_token' => $link->attr('data-delete-modal-token-value')]);

        self::assertResponseRedirects('/track/list');
        self::assertTrue($this->isDeleted());
    }

    /** #1713: Ausblenden und Loeschen starten die Frist, Einblenden beendet sie. */
    public function testHidingAndDeletingStartTheRetentionPeriod(): void
    {
        $toggle = sprintf('/track/%d/toggle', $this->track->getId());

        foreach ([true, false] as $running) {
            $form = $this->client->request('GET', '/track/list')->filter(sprintf('form[action="%s"]', $toggle));
            self::assertGreaterThan(0, $form->count());
            $this->client->submit($form->first()->form());

            self::assertSame($running, null !== $this->removedAt());
        }

        $link = $this->client->request('GET', '/track/list')->filter(sprintf('a[href="/track/%d/delete"]', $this->track->getId()));
        $this->client->request('POST', sprintf('/track/%d/delete', $this->track->getId()), ['_token' => $link->attr('data-delete-modal-token-value')]);

        self::assertNotNull($this->removedAt());
    }

    private function removedAt(): ?string
    {
        return $this->em()->getConnection()->fetchOne('SELECT removed_at FROM track WHERE id = ?', [$this->track->getId()]);
    }

    public function testDeletionNeedsTheToken(): void
    {
        $this->client->request('POST', sprintf('/track/%d/delete', $this->track->getId()), ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->isDeleted());
    }

    public function testApiDoesNotAcceptTheSession(): void
    {
        $this->client->request('DELETE', sprintf('/api/track/%d', $this->track->getId()));

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->isDeleted());
    }
}
