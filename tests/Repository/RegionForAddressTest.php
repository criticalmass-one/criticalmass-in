<?php declare(strict_types=1);

namespace Tests\Repository;

use App\Entity\Region;
use App\Repository\RegionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Welche Region eine neue Stadt anhand ihrer Adresse bekommt (#923). */
final class RegionForAddressTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private RegionRepository $repository;
    /** @var array<string, Region> */
    private array $regions = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->repository = static::getContainer()->get(RegionRepository::class);
        $this->entityManager->getConnection()->beginTransaction();

        $world = $this->repository->findOneBy(['slug' => 'world']);
        self::assertInstanceOf(Region::class, $world);

        $america = $this->add('America', $world);
        $this->add('Georgia', $this->add('United States', $america), 'georgia-state');
        $asia = $this->add('Asia', $world);
        $this->add('Georgia', $asia, 'georgia-country');
        $this->add('Singapore', $asia);
        $this->add('Centro', $this->add('Portugal', $asia));
        // Australien ist im Verzeichnis zugleich Kontinent und Land.
        $this->add('Victoria', $this->add('Australia', $world));
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        $this->entityManager->getConnection()->rollBack();

        parent::tearDown();
    }

    public function testStatesAreLookedUpWithinTheirCountry(): void
    {
        self::assertSame($this->regions['georgia-state'], $this->repository->findForAddress(['Georgia'], ['United States']));
        self::assertSame($this->regions['Victoria'], $this->repository->findForAddress(['Victoria'], ['Australia']));
        self::assertNull($this->repository->findForAddress(['Centro'], ['United States']));
        self::assertSame($this->regions['Centro'], $this->repository->findForAddress(['Centro']), 'Ohne Land zaehlt nur der Name.');
    }

    public function testTheFirstMatchingStateNameWins(): void
    {
        self::assertSame('Berlin', $this->repository->findForAddress(['gibt es nicht', 'Berlin', 'Bayern'], ['Germany'])?->getName());
    }

    public function testCountriesTakeCitiesOnlyWithoutRegions(): void
    {
        self::assertSame($this->regions['Singapore'], $this->repository->findForAddress([], ['Singapore']));
        self::assertSame($this->regions['georgia-country'], $this->repository->findForAddress(['Tbilisi'], ['Georgia']));
        self::assertNull($this->repository->findForAddress(['Aveiro'], ['Portugal']));
        self::assertNull($this->repository->findForAddress([], ['Australia']));
        self::assertNull($this->repository->findForAddress([]));
    }

    private function add(string $name, Region $parent, ?string $key = null): Region
    {
        $key ??= $name;
        $region = (new Region())->setName($name)->setSlug(strtolower($key) . '-test')->setParent($parent);
        $this->entityManager->persist($region);

        return $this->regions[$key] = $region;
    }
}
