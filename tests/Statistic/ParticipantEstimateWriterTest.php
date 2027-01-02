<?php declare(strict_types=1);

namespace Tests\Statistic;

use App\Criticalmass\Statistic\ParticipantEstimateWriter;
use App\Entity\Ride;
use App\Entity\RideEstimate;
use App\Entity\User;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class ParticipantEstimateWriterTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private User $user;
    private Ride $ride;

    protected function setUp(): void
    {
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => 'photodownloader@criticalmass.in']);
        $ride = $this->entityManager->getRepository(Ride::class)->findOneBy([]);
        self::assertInstanceOf(User::class, $user);
        self::assertInstanceOf(Ride::class, $ride);
        $this->user = $user;
        $this->ride = $ride;
        $this->entityManager->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->entityManager->getConnection()->rollBack();
        parent::tearDown();
    }

    private function write(int $participants): RideEstimate
    {
        return static::getContainer()->get(ParticipantEstimateWriter::class)
            ->write($this->user, $this->ride, static fn (RideEstimate $estimate): RideEstimate => $estimate->setEstimatedParticipants($participants)->setDateTime(new \DateTime()));
    }

    public function testASecondEstimateReplacesTheFirst(): void
    {
        $first = $this->write(100);
        $second = $this->write(200);

        self::assertSame($first->getId(), $second->getId());
        self::assertSame(200, $second->getEstimatedParticipants());
        self::assertSame(1, $this->entityManager->getRepository(RideEstimate::class)->count(['user' => $this->user, 'ride' => $this->ride]));
    }

    /** Haelt eine andere Verbindung das Konto, wartet die Abgabe, statt eine zweite Zeile anzulegen. */
    public function testEstimatesOfOneAccountRunOneAfterTheOther(): void
    {
        $connection = $this->entityManager->getConnection();
        $other = DriverManager::getConnection($connection->getParams());
        $other->beginTransaction();
        $other->executeQuery('SELECT id FROM app_user WHERE id = :id FOR UPDATE', ['id' => $this->user->getId()])->fetchOne();
        $connection->executeStatement("SET LOCAL lock_timeout = '200ms'");

        try {
            $this->write(100);
            self::fail('Die Abgabe wartet auf das Konto.');
        } catch (DriverException $exception) {
            self::assertSame('55P03', $exception->getSQLState());
        } finally {
            $other->rollBack();
            $other->close();
        }
    }
}
