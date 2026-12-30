<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\City;
use App\Entity\CityCycle;
use App\Entity\Ride;
use App\Entity\Subride;
use App\Criticalmass\RateLimit\CreationLimit;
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
}
