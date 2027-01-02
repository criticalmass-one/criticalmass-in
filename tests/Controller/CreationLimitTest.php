<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Ride;
use App\Entity\Subride;
use App\Criticalmass\City\CityCreator;
use App\Criticalmass\City\NewCityCheck;
use App\Criticalmass\RateLimit\CreationLimit;
use App\Criticalmass\RateLimit\RideChangeLimit;
use App\Enum\RideDisabledReasonEnum;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Tagesgrenzen fuer neue Eintraege auf der Webseite. Transaktions-isoliert.
 */
final class CreationLimitTest extends AbstractControllerTestCase
{
    private const string USER = 'testuser@criticalmass.in';
    private const string ADMIN = 'admin@criticalmass.in';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em()->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->resetForumLimiters($this->getUser(self::USER));
        $this->resetForumLimiters($this->getUser(self::ADMIN));
        $this->em()->getConnection()->rollBack();
        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function exhaust(string $email, string $limiter): void
    {
        $bucket = static::getContainer()->get('limiter.' . $limiter)->create('user-' . $this->getUser($email)->getId());
        $bucket->consume($bucket->consume(0)->getLimit());
    }

    /**
     * @return iterable<string, array{string, string, string, class-string, array<string, string>}>
     */
    public static function forms(): iterable
    {
        yield 'Stadt' => ['create_city', '/world/europe/germany/hamburg/addcity', 'city', City::class, [
            'city[city]' => 'Grenzstadt', 'city[title]' => 'Critical Mass Grenzstadt', 'city[timezone]' => 'Europe/Berlin', 'city[latitude]' => '53.5', 'city[longitude]' => '9.9',
        ]];
        yield 'Zyklus' => ['create_cycle', '/hamburg/cycles/add', 'city_cycle', CityCycle::class, [
            'city_cycle[location]' => 'Grenzplatz', 'city_cycle[latitude]' => '53.5', 'city_cycle[longitude]' => '9.9',
        ]];
        yield 'Tour' => ['create_ride', '/hamburg/add-ride', 'ride', Ride::class, [
            'ride[title]' => 'Grenztour', 'ride[dateTime][date]' => '2031-05-07', 'ride[dateTime][time]' => '19:00',
        ]];
        yield 'Mini-Mass' => ['create_subride', '{ride}/addsubride', 'subride', Subride::class, [
            'subride[title]' => 'Grenzmasse', 'subride[location]' => 'Altona', 'subride[time]' => '17:30',
        ]];
    }

    /**
     * @param class-string          $class
     * @param array<string, string> $values
     */
    #[DataProvider('forms')]
    public function testAnExhaustedAccountGetsItsInputBackAndAdministratorsAreExempt(string $limiter, string $path, string $name, string $class, array $values): void
    {
        $ride = (new Ride())->setCity($this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']))
            ->setTitle('Grenzprobe')->setSlug('grenzprobe')->setDateTime(new \DateTime('+20 days'));
        $this->em()->persist($ride);
        $this->em()->flush();
        $path = str_replace('{ride}', '/hamburg/grenzprobe', $path);
        $repository = fn () => $this->em()->getRepository($class);
        $before = $repository()->count([]);

        foreach ([self::USER => 0, self::ADMIN => 1] as $email => $added) {
            $this->loginAs($this->client, $email);
            $this->exhaust($email, $limiter);
            $crawler = $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            $form = $crawler->filter(sprintf('form[name="%s"]', $name))->form($values);
            $this->client->submit($form);

            if (0 === $added) {
                self::assertResponseStatusCodeSame(429);
                self::assertStringContainsString(CreationLimit::MESSAGE, (string) $this->client->getResponse()->getContent());
                self::assertSame(array_values($values)[0], $this->client->getCrawler()->filter(sprintf('[name="%s"]', array_key_first($values)))->attr('value'));
            }

            self::assertSame($before + $added, $repository()->count([]), $email);
        }
    }

    public function testACityWithATakenSlugIsRejectedAtTheField(): void
    {
        $this->loginAs($this->client, self::USER);
        $before = $this->em()->getRepository(City::class)->count([]);
        $crawler = $this->client->request('GET', '/world/europe/germany/hamburg/addcity');

        $this->client->submit($crawler->filter('form[name="city"]')->form([
            'city[city]' => 'Hamburg', 'city[title]' => 'Critical Mass Hamburg', 'city[timezone]' => 'Europe/Berlin', 'city[latitude]' => '53.5', 'city[longitude]' => '9.9',
        ]));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Eine Stadt mit der Adresse „hamburg“ gibt es schon.', (string) $this->client->getResponse()->getContent());
        self::assertSame($before, $this->em()->getRepository(City::class)->count([]));
    }

    public function testASlugTakenWhileSavingIsRejectedAtTheField(): void
    {
        $creator = new CityCreator(static::getContainer()->get('doctrine'), $this->createStub(NewCityCheck::class));
        static::getContainer()->set(CityCreator::class, $creator);
        $this->loginAs($this->client, self::USER);
        $crawler = $this->client->request('GET', '/world/europe/germany/hamburg/addcity');
        $this->client->submit($crawler->filter('form[name="city"]')->form([
            'city[city]' => 'Hamburg', 'city[title]' => 'Critical Mass Hamburg', 'city[timezone]' => 'Europe/Berlin', 'city[latitude]' => '53.5', 'city[longitude]' => '9.9',
        ]));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Eine Stadt mit der Adresse „hamburg“ gibt es schon.', (string) $this->client->getResponse()->getContent());
        static::getContainer()->get('doctrine')->resetManager();
    }

    public function testCopyingMiniMassesStopsAtTheLimit(): void
    {
        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        $source = (new Ride())->setCity($city)->setTitle('Vorlage')->setSlug('grenzvorlage')->setDateTime(new \DateTime('2031-03-07 18:00'));
        $target = (new Ride())->setCity($city)->setTitle('Ziel')->setDateTime(new \DateTime('2031-04-04 18:00'));
        $subride = (new Subride())->setRide($source)->setTitle('Zubringer')->setLocation('Altona')->setDateTime(new \DateTime('2031-03-07 17:30'));
        array_map($this->em()->persist(...), [$source, $target, $subride]);
        $this->em()->flush();
        $targetId = $target->getId();
        $this->em()->clear();

        $this->loginAs($this->client, self::USER);
        $this->exhaust(self::USER, 'create_subride');
        $crawler = $this->client->request('GET', '/hamburg/2031-04-04/preparecopysubrides');
        $this->client->submit($crawler->filter('form[action$="/copysubrides/2031-04-04"]')->form());

        self::assertResponseStatusCodeSame(429);
        self::assertSame(0, $this->em()->getRepository(Subride::class)->count(['ride' => $targetId]));
    }

    public function testRideChangesShareALimitPerAccount(): void
    {
        $ride = (new Ride())->setCity($this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']))
            ->setTitle('Grenzprobe')->setSlug('grenzprobe')->setDateTime(new \DateTime('+20 days'));
        $this->em()->persist($ride);
        $this->em()->flush();
        $id = $ride->getId();
        $reload = function () use ($id): Ride {
            $this->em()->clear();

            return $this->em()->find(Ride::class, $id) ?? self::fail('Tour fehlt');
        };

        $this->loginAs($this->client, self::USER);
        $limiter = static::getContainer()->get('limiter.ride_change')->create('user-' . $this->getUser(self::USER)->getId());
        $limiter->consume($limiter->consume(0)->getLimit() - 1);

        // Die letzte Aenderung des Tages geht noch, ein unvollstaendiges Formular zaehlt nicht.
        $edit = fn (array $values) => $this->client->submit($this->client->request('GET', '/hamburg/grenzprobe/edit')->filter('form[name="ride"]')->form($values));
        $edit(['ride[title]' => 'Ohne Datum', 'ride[dateTime][date]' => '', 'ride[dateTime][time]' => '']);
        self::assertResponseIsSuccessful();
        $edit(['ride[title]' => 'Letzte Änderung']);
        self::assertResponseRedirects();
        self::assertSame('Letzte Änderung', $reload()->getTitle());

        $edit(['ride[title]' => 'Eine zu viel']);
        self::assertResponseStatusCodeSame(429);
        self::assertStringContainsString(RideChangeLimit::MESSAGE, (string) $this->client->getResponse()->getContent());
        self::assertSame('Eine zu viel', $this->client->getCrawler()->filter('[name="ride[title]"]')->attr('value'));
        self::assertSame('Letzte Änderung', $reload()->getTitle());

        $this->client->submit($this->client->request('GET', '/hamburg/grenzprobe')->filter('#disable-modal form')->form([
            'ride_disable[disabledReason]' => RideDisabledReasonEnum::cases()[0]->value,
        ]));
        self::assertResponseRedirects();
        self::assertTrue($reload()->isEnabled());
        self::assertStringContainsString(RideChangeLimit::MESSAGE, $this->client->followRedirect()->text());

        $this->em()->getConnection()->executeStatement('UPDATE ride SET enabled = false WHERE id = ?', [$id]);
        $this->client->submit($this->client->request('GET', '/hamburg/grenzprobe')->filter('form[action$="/enable"]')->form());
        self::assertResponseRedirects();
        self::assertFalse($reload()->isEnabled());

        // Administratoren sind ausgenommen.
        $this->loginAs($this->client, self::ADMIN);
        $this->exhaust(self::ADMIN, 'ride_change');
        $edit(['ride[title]' => 'Von der Administration']);
        self::assertResponseRedirects();
        self::assertSame('Von der Administration', $reload()->getTitle());
    }
}
