<?php declare(strict_types=1);

namespace Tests\Criticalmass\City;

use App\Criticalmass\City\CityCreator;
use App\Criticalmass\City\CitySlugException;
use App\Criticalmass\City\NewCityCheck;
use App\Entity\City;
use App\Entity\CitySlug;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Transaktions-isoliert. */
final class CityCreatorTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    private function city(string $name): City
    {
        $city = new City();
        $city->setCity($name)->setTitle('Critical Mass ' . $name);
        $city->setLatitude(50.0);
        $city->setLongitude(10.0);

        return $city;
    }

    public function testSavesTheCityWithItsSlugs(): void
    {
        $city = $this->city('Überprüfstadt');
        static::getContainer()->get(CityCreator::class)->create($city);

        self::assertNotNull($city->getId());
        self::assertSame(
            $city->getSlugs()->count(),
            (int) $this->em->getConnection()->fetchOne('SELECT count(*) FROM cityslug WHERE city_id = ?', [$city->getId()]),
        );
        self::assertNotSame('', $city->getMainSlugString());
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function unusableNames(): iterable
    {
        yield 'vergeben' => ['Hamburg', 'hamburg'];
        yield 'ohne Buchstaben' => ['***', null];
        yield 'zu lang' => [str_repeat('Ö', 40), null];
    }

    #[DataProvider('unusableNames')]
    public function testANameWithoutAFreeSlugIsRejected(string $name, ?string $takenSlug): void
    {
        $city = $this->city($name);

        try {
            static::getContainer()->get(CityCreator::class)->create($city);
            self::fail('Die Stadt wurde gespeichert.');
        } catch (CitySlugException $exception) {
            self::assertSame($takenSlug, $exception->takenSlug);
        }

        self::assertNull($city->getId());
        self::assertNull($city->getMainSlug());
        self::assertCount(0, $city->getSlugs());
    }

    public function testASlugTakenInTheMeantimeIsReportedTheSameWay(): void
    {
        $check = $this->createStub(NewCityCheck::class);
        $creator = new CityCreator(static::getContainer()->get('doctrine'), $check);

        $this->expectException(CitySlugException::class);
        $creator->create($this->city('Hamburg'));
    }

    public function testTheDatabaseKeepsSlugsUnique(): void
    {
        $this->em->persist(new CitySlug('hamburg'));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }
}
