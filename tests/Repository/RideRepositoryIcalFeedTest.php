<?php declare(strict_types=1);

namespace Tests\Repository;

use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Ride;
use App\Repository\RideRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The city iCal feed must only contain enabled rides from the given date on,
 * oldest first, and only those of the requested city.
 */
final class RideRepositoryIcalFeedTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private RideRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get('doctrine')->getManager();
        $this->repository = self::getContainer()->get(RideRepository::class);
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

    private function city(string $name): City
    {
        $city = new City();
        $city->setCity($name);
        $city->setTitle('Critical Mass ' . $name);
        $city->setCreatedAt(new \DateTime());
        $this->em->persist($city);

        $slug = new CitySlug();
        $slug->setSlug('ical-' . substr(md5(uniqid('', true)), 0, 10));
        $slug->setCity($city);
        $this->em->persist($slug);
        $city->setMainSlug($slug);

        return $city;
    }

    private function ride(City $city, string $date, bool $enabled = true): Ride
    {
        $ride = new Ride();
        $ride->setCity($city);
        $ride->setDateTime(new \DateTime($date, new \DateTimeZone('UTC')));
        $ride->setTitle('Ride ' . $date);
        $ride->setEnabled($enabled);
        $this->em->persist($ride);

        return $ride;
    }

    public function testFeedContainsOnlyEnabledRidesOfTheCitySinceTheGivenDate(): void
    {
        $city = $this->city('Feedstadt');
        $otherCity = $this->city('Andere Stadt');

        $this->ride($city, '2026-01-30 18:00:00');
        $disabled = $this->ride($city, '2026-03-27 18:00:00', false);
        $later = $this->ride($city, '2026-04-24 18:00:00');
        $earlier = $this->ride($city, '2026-02-27 18:00:00');
        $this->ride($otherCity, '2026-03-13 18:00:00');

        $this->em->flush();

        $rides = $this->repository->findRidesForCityIcalFeed($city, new \DateTimeImmutable('2026-02-01 00:00:00', new \DateTimeZone('UTC')));

        self::assertSame(
            [$earlier->getId(), $later->getId()],
            array_map(static fn (Ride $ride): ?int => $ride->getId(), $rides)
        );
        self::assertNotContains($disabled, $rides);
    }
}
