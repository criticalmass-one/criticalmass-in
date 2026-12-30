<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoUpdate;

use App\Entity\Photo;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Aendert ein Foto auf dem Stand, der in der Datenbank steht: sperrt die Zeile, laedt
 * das Foto neu, fuehrt die Aenderung aus und speichert, alles in einer Transaktion.
 *
 * Sichtbarkeit, Dateinamen und endgueltiges Loeschen haengen voneinander ab. Ohne die
 * Sperre entschiede eine Anfrage nach dem Stand, den sie beim Laden gelesen hat,
 * waehrend eine andere das Foto gerade ausblendet oder seine Dateien loescht.
 *
 * Das Neuladen verwirft ungespeicherte Aenderungen am Foto; alles gehoert deshalb in
 * $change. Laeuft schon eine Transaktion, haelt sie die Sperre bis zu ihrem Ende.
 */
class LockedPhotoUpdater
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(Photo): T $change
     *
     * @return T
     */
    public function update(Photo $photo, callable $change): mixed
    {
        return $this->entityManager->getConnection()->transactional(function () use ($photo, $change): mixed {
            // Nicht ueber lock() oder refresh(): Deren Joins vertragen in PostgreSQL kein FOR UPDATE.
            $this->entityManager->getConnection()->executeQuery('SELECT id FROM photo WHERE id = :id FOR UPDATE', ['id' => $photo->getId()]);
            $this->entityManager->refresh($photo);

            $result = $change($photo);

            $this->entityManager->flush();

            return $result;
        });
    }
}
