<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\SocialNetwork\FeedsApi\Dto\Network;
use App\Criticalmass\SocialNetwork\NetworkManager\NetworkManagerInterface;
use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Ride;
use App\Entity\SocialNetworkProfile;
use App\Entity\Subride;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Staedte, Touren, Mini-Masses und Zyklen darf jedes angemeldete Konto bearbeiten
 * (Wiki). Umso wichtiger ist, dass keine fremde Seite es in dessen Namen tut:
 * Geschrieben wird nur per POST mit gueltigem Token.
 */
class WikiEditProtectionTest extends AbstractControllerTestCase
{
    private const string USER = 'cyclist@criticalmass.in';
    private const array TABLES = ['city', 'cityslug', 'ride', 'subride', 'city_cycle', 'social_network_profile'];

    private KernelBrowser $client;
    private Ride $ride;
    private Subride $subride;
    private CityCycle $cycle;
    private SocialNetworkProfile $profile;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Eine Verbindung fuer alle Anfragen, damit am Ende alles zurueckgerollt wird.
        $this->client->disableReboot();
        $this->connection()->beginTransaction();

        static::getContainer()->set('http_client', new MockHttpClient(static fn (): MockResponse => new MockResponse('[]')));
        $network = new Network(1, 'homepage', 'Homepage', 'far fa-globe', '#ffffff', '#000000', '#^https?://#');
        $networkManager = $this->createStub(NetworkManagerInterface::class);
        $networkManager->method('getNetworkList')->willReturn(['homepage' => $network]);
        $networkManager->method('hasNetwork')->willReturn(true);
        $networkManager->method('getNetwork')->willReturn($network);
        static::getContainer()->set(NetworkManagerInterface::class, $networkManager);

        $city = $this->em()->getRepository(City::class)
            ->createQueryBuilder('c')
            ->join('c.mainSlug', 'cs')
            ->where('cs.slug = :slug')
            ->setParameter('slug', 'hamburg')
            ->getQuery()
            ->getSingleResult();

        // Eine fremde Tour: Das Konto des Tests hat sie nicht angelegt.
        $this->ride = (new Ride())
            ->setCity($city)
            ->setTitle('Wikitour')
            ->setUser($this->getUser('testuser@criticalmass.in'))
            ->setDateTime(new \DateTime('1993-08-27 17:00:00', new \DateTimeZone('UTC')));
        $this->subride = (new Subride())
            ->setRide($this->ride)
            ->setTitle('Wiki-Mini-Mass')
            ->setDateTime(new \DateTime('1993-08-27 18:00:00'))
            ->setLocation('Rathausmarkt')
            ->setLatitude(53.55)
            ->setLongitude(9.99)
            ->setUser($this->getUser('testuser@criticalmass.in'));
        $target = (new Ride())
            ->setCity($city)
            ->setTitle('Zieltour')
            ->setDateTime(new \DateTime('1993-09-24 17:00:00', new \DateTimeZone('UTC')));
        $this->em()->persist($this->ride);
        $this->em()->persist($this->subride);
        $this->profile = (new SocialNetworkProfile())
            ->setCity($city)
            ->setIdentifier('https://example.org/alt')
            ->setNetwork('homepage')
            ->setCreatedAt(new \DateTime())
            ->setEnabled(true);
        $this->em()->persist($target);
        $this->em()->persist($this->profile);
        $this->em()->flush();

        $cycle = $this->em()->getRepository(CityCycle::class)->findOneBy(['city' => $city, 'disabledAt' => null]);
        self::assertNotNull($cycle);
        $this->cycle = $cycle;

        $this->loginAs($this->client, self::USER);
        foreach (['cycle_execute', 'socialnetwork_add', 'socialnetwork_change'] as $limiter) {
            static::getContainer()->get('limiter.' . $limiter)->create('user-' . $this->getUser(self::USER)->getId())->reset();
        }

        $this->em()->clear();
    }

    protected function tearDown(): void
    {
        if ($this->connection()->isTransactionActive()) {
            $this->connection()->rollBack();
        }

        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function connection(): Connection
    {
        return static::getContainer()->get('doctrine')->getConnection();
    }

    private function url(string $url): string
    {
        return strtr($url, [
            '{ride}' => '/hamburg/1993-08-27',
            '{subride}' => (string) $this->subride->getId(),
            '{cycle}' => (string) $this->cycle->getId(),
            '{profile}' => (string) $this->profile->getId(),
        ]);
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $snapshot = [];

        foreach (self::TABLES as $table) {
            $snapshot[$table] = (string) json_encode(
                $this->connection()->fetchAllAssociative(sprintf('SELECT * FROM %s ORDER BY id', $table)),
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
            );
        }

        return $snapshot;
    }

    /** @param array<string, string> $change */
    #[DataProvider('forms')]
    public function testFormsWriteOnlyWithAValidToken(string $url, string $formName, array $change): void
    {
        $crawler = $this->client->request('GET', $this->url($url));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter(sprintf('form[name="%s"]', $formName))->form($change);
        self::assertSame('POST', $form->getMethod());

        $tokenField = $formName . '[_token]';
        $field = $form->get($tokenField);
        self::assertInstanceOf(FormField::class, $field);
        $token = $field->getValue();
        $before = $this->snapshot();

        $field->setValue('falsch');
        $this->client->submit($form);
        $this->em()->clear();
        self::assertSame($before, $this->snapshot(), 'Falsches Token darf nichts aendern.');

        // Dieselben Werte per Link statt per Formular.
        $field->setValue($token);
        $this->client->request('GET', $form->getUri(), $form->getPhpValues());
        $this->em()->clear();
        self::assertSame($before, $this->snapshot(), 'GET darf nichts aendern.');

        // Gegenprobe: Mit gueltigem Token speichert das fremde Konto.
        $this->client->submit($form);
        self::assertLessThan(400, $this->client->getResponse()->getStatusCode());
        $this->em()->clear();
        self::assertNotSame($before, $this->snapshot());
    }

    /** @return iterable<string, array{string, string, array<string, string>}> */
    public static function forms(): iterable
    {
        yield 'edit ride' => ['{ride}/edit', 'ride', ['ride[title]' => 'Neuer Titel']];
        yield 'add ride' => ['/hamburg/add-ride', 'ride', ['ride[title]' => 'Neue Tour', 'ride[dateTime][date]' => '1994-01-28', 'ride[dateTime][time]' => '18:00']];
        yield 'social preview' => ['{ride}/socialpreview', 'ride_social_preview', ['ride_social_preview[socialDescription]' => 'Neuer Text']];
        yield 'edit city' => ['/hamburg/edit', 'city', ['city[title]' => 'Critical Mass Neu']];
        yield 'add subride' => ['{ride}/addsubride', 'subride', ['subride[title]' => 'Neue Mini-Mass', 'subride[location]' => 'Altona', 'subride[time]' => '17:30']];
        yield 'edit subride' => ['{ride}/editsubride/{subride}', 'subride', ['subride[title]' => 'Umbenannt']];
        yield 'add cycle' => ['/hamburg/cycles/add', 'city_cycle', ['city_cycle[location]' => 'Neuer Treffpunkt']];
        yield 'edit cycle' => ['/hamburg/cycles/{cycle}/edit', 'city_cycle', ['city_cycle[location]' => 'Neuer Treffpunkt']];
        yield 'add city profile' => ['/hamburg/socialnetwork/add', 'social_network_profile_add', ['social_network_profile_add[identifier]' => 'https://example.org/wiki', 'social_network_profile_add[network]' => 'homepage']];
        yield 'add ride profile' => ['{ride}/socialnetwork/add', 'social_network_profile_add', ['social_network_profile_add[identifier]' => 'https://example.org/wiki', 'social_network_profile_add[network]' => 'homepage']];
        yield 'edit profile' => ['/socialnetwork/{profile}/edit', 'social_network_profile_edit', ['social_network_profile_edit[identifier]' => 'https://example.org/wiki', 'social_network_profile_edit[network]' => 'homepage']];
        yield 'cancel ride' => ['{ride}', 'ride_disable', []];
    }

    #[DataProvider('actions')]
    public function testActionsWriteOnlyWithAValidToken(string $url, string $tokenId): void
    {
        if (str_ends_with($url, '/enable')) {
            $this->connection()->executeStatement('UPDATE ride SET enabled = false WHERE id = ?', [$this->ride->getId()]);
        }

        $url = $this->url($url);
        $before = $this->snapshot();

        foreach (['GET', 'POST'] as $method) {
            $this->client->request($method, $url, ['_token' => 'falsch']);
            $this->em()->clear();
            self::assertSame($before, $this->snapshot(), $method . ' ohne gueltiges Token darf nichts aendern.');
        }

        $tokenId = strtr($tokenId, ['{ride}' => (string) $this->ride->getId(), '{cycle}' => (string) $this->cycle->getId()]);
        $this->client->request('GET', '/hamburg/edit');
        $session = $this->client->getRequest()->getSession();
        $session->set('_csrf/' . $tokenId, 'gueltig');
        $session->save();

        $this->client->request('GET', $url, ['_token' => 'gueltig']);
        $this->em()->clear();
        self::assertSame($before, $this->snapshot(), 'GET darf auch mit Token nichts aendern.');

        $this->client->request('POST', $url, ['_token' => 'gueltig']);
        $this->em()->clear();
        self::assertNotSame($before, $this->snapshot());
    }

    /** @return iterable<string, array{string, string}> */
    public static function actions(): iterable
    {
        yield 'reinstate ride' => ['{ride}/enable', 'ride_enable_{ride}'];
        yield 'copy subrides' => ['{ride}/copysubrides/1993-09-24', 'subride_copy_{ride}'];
        yield 'end cycle' => ['/hamburg/cycles/{cycle}/disable', 'citycycle_disable_{cycle}'];
    }
}
