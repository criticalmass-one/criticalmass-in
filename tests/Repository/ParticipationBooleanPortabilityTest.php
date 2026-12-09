<?php declare(strict_types=1);

namespace Tests\Repository;

use App\Entity\Participation;
use App\Entity\Ride;
use App\Entity\User;
use App\Repository\ParticipationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Boolesche Spalten muessen gegen einen Wahrheitswert verglichen werden.
 *
 * `$builder->expr()->eq('p.goingYes', true)` sieht aus wie ein Vergleich mit
 * einem Wert, ist aber keiner: Das zweite Argument ist ein DQL-Bruchstueck.
 * Aus dem PHP-true wurde die Zeichenkette "1", und die Abfrage lautete
 * "goingYes = 1".
 *
 * MySQL nahm das hin. PostgreSQL nicht:
 *
 *     SQLSTATE[42883]: Undefined function: operator does not exist:
 *     boolean = integer
 *
 * Seit dem Umzug am 05.09.2026 endete /profile/participation/list damit im
 * 500er -- eine Seite hinter der Anmeldung, weshalb es fuenf Tage dauerte, bis
 * es jemandem auffiel. Die Testsuite lief die ganze Zeit gruen, weil kein Test
 * diese drei Zweige je betrat.
 *
 * Die Tests hier rufen jede Kombination auf. Sie pruefen bewusst kein
 * Ergebnis: Was zurueckkommt, haengt an den Fixtures. Es geht darum, dass die
 * Datenbank die Abfrage ueberhaupt annimmt.
 */
class ParticipationBooleanPortabilityTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private ?Participation $eigeneTeilnahme = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get('doctrine')->getManager();
    }

    protected function tearDown(): void
    {
        if (null !== $this->eigeneTeilnahme) {
            $teilnahme = $this->entityManager->find(Participation::class, $this->eigeneTeilnahme->getId());

            if (null !== $teilnahme) {
                $this->entityManager->remove($teilnahme);
                $this->entityManager->flush();
            }

            $this->eigeneTeilnahme = null;
        }

        parent::tearDown();
    }

    private function repository(): ParticipationRepository
    {
        $repository = static::getContainer()->get(ParticipationRepository::class);
        self::assertInstanceOf(ParticipationRepository::class, $repository);

        return $repository;
    }

    /**
     * Ein Konto mit mindestens einer Teilnahme -- an einem Konto ohne
     * Teilnahmen liefe die Abfrage zwar auch, aber der Vergleich stuende dann
     * in einem Zweig, den die Datenbank womoeglich wegoptimiert.
     *
     * Die Fixtures legen keine Teilnahme an. Damit der Test nicht davon lebt,
     * dass ein frueher laufender Test eine hinterlassen hat, legt er seine
     * eigene an und raeumt sie in tearDown() wieder ab.
     */
    private function teilnehmendesKonto(): User
    {
        $konto = $this->entityManager->getRepository(User::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(User::class, $konto, 'Die Fixtures kennen kein Konto.');

        $tour = $this->entityManager->getRepository(Ride::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(Ride::class, $tour, 'Die Fixtures kennen keine Tour.');

        $teilnahme = (new Participation())
            ->setUser($konto)
            ->setRide($tour)
            ->setGoingYes(true)
            ->setGoingMaybe(false)
            ->setGoingNo(false);

        $this->entityManager->persist($teilnahme);
        $this->entityManager->flush();

        $this->eigeneTeilnahme = $teilnahme;

        return $konto;
    }

    public function testFilteringByYesIsAcceptedByTheDatabase(): void
    {
        $ergebnis = $this->repository()->findByUser($this->teilnehmendesKonto(), true);

        self::assertContainsOnlyInstancesOf(Participation::class, $ergebnis);
    }

    public function testFilteringByMaybeIsAcceptedByTheDatabase(): void
    {
        $ergebnis = $this->repository()->findByUser($this->teilnehmendesKonto(), false, true);

        self::assertContainsOnlyInstancesOf(Participation::class, $ergebnis);
    }

    public function testFilteringByNoIsAcceptedByTheDatabase(): void
    {
        $ergebnis = $this->repository()->findByUser($this->teilnehmendesKonto(), false, false, true);

        self::assertContainsOnlyInstancesOf(Participation::class, $ergebnis);
    }

    /**
     * Die Profilseite fragt alle drei nacheinander ab, auf demselben Builder-
     * Muster. Der Reihe nach, damit auch die Kombination durchlaeuft.
     */
    public function testTheProfilePageAsksForAllThreeInARow(): void
    {
        $konto = $this->teilnehmendesKonto();
        $repository = $this->repository();

        self::assertContainsOnlyInstancesOf(Participation::class, $repository->findByUser($konto, true));
        self::assertContainsOnlyInstancesOf(Participation::class, $repository->findByUser($konto, false, true));
        self::assertContainsOnlyInstancesOf(Participation::class, $repository->findByUser($konto, false, false, true));
    }

    /**
     * Und ohne jeden Filter -- der Zweig, der schon vorher lief.
     */
    public function testFilteringByNothingStillWorks(): void
    {
        self::assertContainsOnlyInstancesOf(Participation::class, $this->repository()->findByUser($this->teilnehmendesKonto()));
    }
}
