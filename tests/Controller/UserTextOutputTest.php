<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Entity\City;
use App\Entity\Ride;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Frei eingegebene Namen in Kopfzeilen und kopierbaren Schnipseln, dazu die Grenze
 * fuer das Zeichnen der Stadtbilder. Transaktions-isoliert.
 */
final class UserTextOutputTest extends AbstractControllerTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em()->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        static::getContainer()->get('limiter.city_image')->create('127.0.0.1')->reset();
        $this->em()->getConnection()->rollBack();
        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get('doctrine')->getManager();
    }

    private function hamburg(): City
    {
        $city = $this->em()->getRepository(City::class)->findOneBy(['city' => 'Hamburg']);
        self::assertInstanceOf(City::class, $city);

        return $city;
    }

    public function testTheMarkdownSnippetStaysOneImageLink(): void
    {
        $this->hamburg()->setTitle("Masse](x) <b>\n\n# Mehr");
        $this->em()->flush();

        foreach (['v1', 'v2'] as $design) {
            $this->client->getCookieJar()->set(new Cookie('cm_design', $design));
            $crawler = $this->client->request('GET', '/hamburg/einbinden');
            self::assertResponseIsSuccessful();
            self::assertStringStartsWith('[![Masse\](x) &lt;b&gt; # Mehr](http', $crawler->filter('#embed-banner-markdown')->text(null, false));
        }
    }

    public function testCalendarFileNamesAreQuoted(): void
    {
        $city = $this->hamburg();
        $this->em()->persist((new Ride())->setCity($city)->setTitle('Tour"; filename="a.exe')->setSlug('dateiname')->setDateTime(new \DateTime('+20 days')));
        $city->setCity('Ham"burg');
        $this->em()->flush();

        foreach (['/hamburg/dateiname/ical' => 'attachment; filename="Tour_; filename=_a.exe.ics"', '/hamburg/ical' => 'attachment; filename=Ham_burg.ics'] as $path => $expected) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertStringStartsWith($expected, (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        }
    }

    public function testDrawingCityImagesIsLimited(): void
    {
        $year = (int) $this->em()->getConnection()->fetchOne('SELECT max(extract(year from datetime)) FROM ride WHERE city_id = ? AND enabled AND datetime < now()', [$this->hamburg()->getId()]);
        $paths = ['/hamburg/termin.png', sprintf('/hamburg/jahr/%d.png', $year)];

        foreach ($paths as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
        }

        $limiter = static::getContainer()->get('limiter.city_image')->create('127.0.0.1');
        $limiter->consume($limiter->consume(0)->getRemainingTokens());

        foreach ($paths as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(429, $path);
        }
    }
}
