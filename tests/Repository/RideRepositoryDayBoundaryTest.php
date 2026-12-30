<?php declare(strict_types=1);

namespace Tests\Repository;

use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Ride;
use App\Repository\RideRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Touren am Rand des UTC-Tages: Eine New-Yorker Abendtour um 19 Uhr Ortszeit beginnt im
 * Winter genau um 00:00:00 UTC und war über ihr Datum nicht auffindbar.
 */
final class RideRepositoryDayBoundaryTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine')->getManager();
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string, bool}> */
    public static function rideTimes(): iterable
    {
        yield 'letzte Sekunde des Vortags' => ['2026-12-25 23:59:59', false];
        yield 'Tagesbeginn' => ['2026-12-26 00:00:00', true];
        yield 'mitten am Tag' => ['2026-12-26 12:00:00', true];
        yield 'letzte Sekunde des Tages' => ['2026-12-26 23:59:59', true];
        yield 'Beginn des Folgetags' => ['2026-12-27 00:00:00', false];
    }

    #[DataProvider('rideTimes')]
    public function testRideIsFoundOnItsUtcDay(string $dateTime, bool $expected): void
    {
        [$city, $slugString] = $this->city();
        $ride = $this->ride($city, $dateTime);
        $this->em->flush();

        /** @var RideRepository $repository */
        $repository = $this->em->getRepository(Ride::class);
        $day = new \DateTime('2026-12-26', new \DateTimeZone('UTC'));
        $expectedRide = $expected ? $ride : null;

        self::assertSame($expectedRide, $repository->findOneByCitySlugAndDay($slugString, $day));
        self::assertSame($expectedRide, $repository->findCityRideByDate($city, $day));
        self::assertSame($expectedRide, $repository->findByCitySlugAndRideDate($slugString, '2026-12-26'));
    }

    /** Die Adresse mit dem Datum gehoert der Tour ohne eigenen Slug, egal wann sie angelegt wurde. */
    public function testTheDateLeadsToTheRideWithoutItsOwnSlug(): void
    {
        [$city, $slugString] = $this->city();
        $this->ride($city, '2026-12-26 18:00:00')->setSlug('kidical-mass-dezember-2026');
        $this->em->flush();
        $ride = $this->ride($city, '2026-12-26 18:00:00');
        $this->em->flush();
        $this->ride($city, '2026-12-26 18:00:00')->setSlug('lichterfahrt-dezember-2026');
        $this->em->flush();

        /** @var RideRepository $repository */
        $repository = $this->em->getRepository(Ride::class);
        $day = new \DateTime('2026-12-26', new \DateTimeZone('UTC'));

        self::assertSame($ride, $repository->findOneByCitySlugAndDay($slugString, $day));
        self::assertSame($ride, $repository->findCityRideByDate($city, $day));
        self::assertSame($ride, $repository->findByCitySlugAndRideDate($slugString, '2026-12-26'));
        self::assertSame($ride, $repository->findFirstByCitySlugAndMonth($slugString, $day));
    }

    /** @return array{City, string} */
    private function city(): array
    {
        $slugString = 'tagesrand-' . substr(md5(uniqid('', true)), 0, 10);

        $city = new City();
        $city->setCity('Tagesrandstadt');
        $city->setTitle('Critical Mass Tagesrandstadt');
        $city->setCreatedAt(new \DateTime());
        $this->em->persist($city);

        $slug = new CitySlug();
        $slug->setSlug($slugString);
        $slug->setCity($city);
        $this->em->persist($slug);
        $city->setMainSlug($slug);

        return [$city, $slugString];
    }

    private function ride(City $city, string $dateTime): Ride
    {
        $ride = new Ride();
        $ride->setCity($city);
        $ride->setTitle('Tagesrand-Tour');
        $ride->setDateTime(new \DateTime($dateTime, new \DateTimeZone('UTC')));
        $this->em->persist($ride);

        return $ride;
    }
}
