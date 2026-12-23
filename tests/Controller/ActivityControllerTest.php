<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Activity\ActivityFileStorage;
use App\Criticalmass\Activity\ActivityImporter;
use App\Criticalmass\Activity\ActivityMetadata;
use App\Entity\Activity;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Tests\Criticalmass\Activity\ActivityTestFiles;

/**
 * Aktivitäten sind privat und vorerst nur für Konten mit ROLE_ACTIVITIES da.
 */
class ActivityControllerTest extends AbstractControllerTestCase
{
    private const string OWNER_EMAIL = 'testuser@criticalmass.in';
    private const string SOURCE = 'test';

    /** @var array<int, array<string>|null> Rollen vor dem Test, je Konto */
    private array $originalRoles = [];

    protected function tearDown(): void
    {
        $manager = $this->manager();
        $manager->clear();
        $storage = static::getContainer()->get(ActivityFileStorage::class);

        foreach ($manager->getRepository(Activity::class)->findBy(['source' => self::SOURCE]) as $activity) {
            $storage->delete($activity->getFilename());
            $manager->remove($activity);
        }

        foreach ($this->originalRoles as $id => $roles) {
            $manager->find(User::class, $id)?->setRoles($roles);
        }

        $manager->flush();

        parent::tearDown();
    }

    public function testGuestsAreSentToTheLogin(): void
    {
        $client = static::createClient();
        $client->request('GET', '/aktivitaeten');

        $this->assertResponseRedirects();
    }

    public function testAccountsWithoutTheRoleAreRefused(): void
    {
        $client = static::createClient();
        $this->loginAs($client, self::OWNER_EMAIL);

        $client->request('GET', '/aktivitaeten');
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(0, $client->request('GET', '/')->filter('a[href="/aktivitaeten"]')->count());
    }

    public function testTheListShowsOwnActivitiesWithTotals(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $this->activity($owner, 'Abendradfahrt', 'Ride', '2026-05-03 16:00:00');
        $this->activity($owner, 'Mittagsspaziergang', 'Walk', '2025-05-04 10:00:00');
        $this->activity($this->otherUser(), 'Fremde Fahrt', 'Ride', '2026-05-05 10:00:00');

        $crawler = $client->request('GET', '/aktivitaeten');

        $this->assertResponseIsSuccessful();
        $text = $crawler->filter('#activity-list')->text();
        $this->assertStringContainsString('Abendradfahrt', $text);
        $this->assertStringContainsString('Mittagsspaziergang', $text);
        $this->assertStringNotContainsString('Fremde Fahrt', $text);
        $this->assertStringContainsString('03.05.2026 18:00', $text, 'Ortszeit der Aktivität, nicht UTC');
        $this->assertGreaterThan(0, $crawler->filter('a[href="/aktivitaeten"]')->count(), 'Menüpunkt');

        $crawler = $client->request('GET', '/aktivitaeten?sport=walk');
        $text = $crawler->filter('#activity-list tbody')->text();
        $this->assertStringContainsString('Mittagsspaziergang', $text);
        $this->assertStringNotContainsString('Abendradfahrt', $text);

        $crawler = $client->request('GET', '/aktivitaeten?year=2026');
        $text = $crawler->filter('#activity-list tbody')->text();
        $this->assertStringContainsString('Abendradfahrt', $text);
        $this->assertStringNotContainsString('Mittagsspaziergang', $text);

        $client->request('GET', '/aktivitaeten?sport=quatsch&year=abc');
        $this->assertResponseIsSuccessful();
    }

    public function testTheViewShowsNumbersMapAndCurves(): void
    {
        $client = static::createClient();
        $owner = $this->grant($client, self::OWNER_EMAIL);
        $activity = $this->activity($owner, 'Abendradfahrt', 'Ride', '2026-05-03 16:00:00');

        $crawler = $client->request('GET', '/aktivitaeten/' . $activity->getId());

        $this->assertResponseIsSuccessful();
        $this->assertSame('Abendradfahrt', $crawler->filter('h1')->text());
        $this->assertStringContainsString('30:00', $crawler->filter('#activity-numbers')->text());
        $this->assertCount(1, $crawler->filter('[data-controller="map--map"][data-map--map-polyline-value]'));
        $this->assertCount(1, $crawler->filter('[data-controller="track-analysis"]'));
        $this->assertStringContainsString('5 km', str_replace("\u{a0}", ' ', $crawler->filter('#activity-best-efforts')->text()));
    }

    public function testForeignActivitiesAreNotFoundEvenForAdmins(): void
    {
        $client = static::createClient();
        $this->grant($client, self::OWNER_EMAIL);
        $foreign = $this->activity($this->otherUser(), 'Fremde Fahrt', 'Ride', '2026-05-05 10:00:00');

        $client->request('GET', '/aktivitaeten/' . $foreign->getId());
        $this->assertResponseStatusCodeSame(404);

        $admin = null;

        foreach ($this->manager()->getRepository(User::class)->findAll() as $candidate) {
            if ($candidate->hasRole('ROLE_ADMIN') && $candidate->getId() !== $foreign->getUser()->getId()) {
                $admin = $candidate;

                break;
            }
        }

        if ($admin instanceof User) {
            $this->grant($client, (string) $admin->getEmail());
            $client->request('GET', '/aktivitaeten/' . $foreign->getId());
            $this->assertResponseStatusCodeSame(404);
        }
    }

    private function grant(KernelBrowser $client, string $email): User
    {
        $user = $this->getUser($email);
        $this->originalRoles[(int) $user->getId()] ??= array_values(array_diff($user->getRoles(), ['ROLE_ACTIVITIES']));
        $user->setRoles(array_values(array_unique([...$user->getRoles(), 'ROLE_ACTIVITIES'])));
        $this->manager()->flush();

        $client->loginUser($user, 'user');

        return $user;
    }

    private function otherUser(): User
    {
        return $this->manager()->getRepository(User::class)->createQueryBuilder('u')
            ->where('u.email != :email')
            ->setParameter('email', self::OWNER_EMAIL)
            ->orderBy('u.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleResult();
    }

    private function activity(User $user, string $title, string $sport, string $start): Activity
    {
        $file = tempnam(sys_get_temp_dir(), 'activity_');
        file_put_contents($file, ActivityTestFiles::gpx($start));

        $result = static::getContainer()->get(ActivityImporter::class)->import($user, $file, 'fahrt.gpx', new ActivityMetadata(self::SOURCE, null, $title, $sport));
        unlink($file);

        $this->assertNotNull($result->activity, (string) $result->reason);
        $this->manager()->flush();

        return $result->activity;
    }

    private function manager(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }
}
