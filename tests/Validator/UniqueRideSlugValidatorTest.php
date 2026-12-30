<?php declare(strict_types=1);

namespace Tests\Validator;

use App\Entity\City;
use App\Entity\Ride;
use App\Repository\RideRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Ein neuer Slug ist je Stadt frei, Doppelte im Bestand bleiben bearbeitbar.
 */
final class UniqueRideSlugValidatorTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->em = static::getContainer()->get('doctrine')->getManager();
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->rollBack();
        parent::tearDown();
    }

    private function ride(string $city, string $date): Ride
    {
        return (new Ride())
            ->setCity($this->em->getRepository(City::class)->findOneBy(['city' => $city]))
            ->setTitle('Slugtest')
            ->setSlug('slugtest')
            ->setDateTime(new \DateTime($date));
    }

    /** @return list<string> */
    private function invalidPaths(Ride $ride): array
    {
        return array_map(
            static fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(),
            iterator_to_array(static::getContainer()->get(ValidatorInterface::class)->validate($ride), false),
        );
    }

    public function testANewSlugIsUniquePerCity(): void
    {
        $this->em->persist($this->ride('Hamburg', '2031-05-07 17:00')->setEnabled(false));
        $this->em->flush();

        self::assertSame(['slug'], $this->invalidPaths($this->ride('Hamburg', '2031-05-08 17:00')));
        self::assertSame([], $this->invalidPaths($this->ride('Berlin', '2031-05-08 17:00')));
    }

    public function testStoredDuplicatesStayEditableAndTheAddressBelongsToTheOlder(): void
    {
        $first = $this->ride('Hamburg', '2031-05-07 17:00');
        $second = $this->ride('Hamburg', '2031-05-08 17:00');
        $third = $this->ride('Hamburg', '2031-05-09 17:00')->setSlug('slugtest-frei');
        $this->em->persist($first);
        $this->em->flush();
        $this->em->persist($second);
        $this->em->persist($third);
        $this->em->flush();
        // Eine Aenderung legt die Zeile in PostgreSQL ans Ende der Tabelle.
        $this->em->getConnection()->executeStatement("UPDATE ride SET title = 'Neu' WHERE id = ?", [$first->getId()]);

        self::assertSame([], $this->invalidPaths($second->setTitle('Neuer Titel')));
        self::assertSame(['slug'], $this->invalidPaths($third->setSlug('slugtest')));

        $repository = $this->em->getRepository(Ride::class);
        self::assertInstanceOf(RideRepository::class, $repository);
        self::assertSame($first, $repository->findOneByCityAndSlug($first->getCity(), 'slugtest'));
        self::assertSame($first, $repository->findOneByCitySlugAndSlug('hamburg', 'slugtest'));
    }
}
