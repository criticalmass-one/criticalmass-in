<?php declare(strict_types=1);

namespace App\Criticalmass\Forum;

use App\Entity\Thread;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Schreibt in ein Thema nur, wenn es im Augenblick des Schreibens offen ist.
 *
 * Die Zeile des Themas ist dabei gesperrt: Zurueckziehen und Schliessen warten,
 * bis die Antwort gespeichert ist, oder sind vorher fertig und werden gesehen.
 */
class OpenThreadTransaction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Liest das Thema neu; nicht gespeicherte Aenderungen daran gehen verloren.
     *
     * @param \Closure(): void $write darf persistieren, gespeichert wird hier
     *
     * @return bool false, wenn das Thema keine Beitraege mehr annimmt
     */
    public function write(Thread $thread, \Closure $write): bool
    {
        return $this->entityManager->wrapInTransaction(function () use ($thread, $write): bool {
            $this->entityManager->lock($thread, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($thread);

            if (!$thread->isOpenForPosts() || $thread->isLocked()) {
                return false;
            }

            $write();

            return true;
        });
    }
}
