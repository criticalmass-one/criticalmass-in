<?php declare(strict_types=1);

namespace App\Criticalmass\Moderation;

use App\Entity\CityCycle;
use App\Entity\Ride;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Aendert eine Tour oder einen Zyklus auf dem Stand, der gerade in der Datenbank steht.
 *
 * Absage, Enddatum und das Kennzeichen der Administration haengen voneinander ab: Wer
 * eines davon schreibt, prueft es zuerst. Die Zeile bleibt deshalb von der Pruefung bis
 * zum Speichern gesperrt, eine zweite Aenderung wartet und sieht danach das Ergebnis der
 * ersten. Rechte und Formulare gehoeren in die uebergebene Funktion, weil der frische
 * Stand erst dort vorliegt.
 */
final class LockedChange
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Die Funktion speichert selbst (flush); ohne flush bleibt alles, wie es war.
     *
     * @template T
     *
     * @param callable(): T $change
     *
     * @return T
     */
    public function apply(Ride|CityCycle $entity, callable $change): mixed
    {
        return $this->entityManager->getConnection()->transactional(function () use ($entity, $change): mixed {
            $this->entityManager->lock($entity, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($entity);

            return $change();
        });
    }
}
