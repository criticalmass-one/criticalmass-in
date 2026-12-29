<?php declare(strict_types=1);

namespace App\EventSubscriber;

use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Beantwortet eine ID, die nicht in die Datenbankspalte passt, mit 404 statt 500.
 *
 * Die Routen verlangen fuer `{id}` hoechstens `\d+`. Eine zwanzigstellige Zahl
 * passt dazu, aber nicht in einen PostgreSQL-`integer` (groesster Wert
 * 2147483647): Die Abfrage scheitert dann mit SQLSTATE 22003 „Numeric value out
 * of range“. Eine solche ID kann es nicht geben — die richtige Auskunft ist
 * „nicht gefunden“, nicht ein Serverfehler. Am 10.12.2026 betraf das rund 40
 * Routen (Fotos, Tracks, Beitraege, Zyklen, API).
 *
 * Eine obere Schranke in jeder Route waere die Alternative, liesse aber jede
 * neue Route wieder offen, und schon `9999999999` (zehn Stellen) laeuft ueber.
 *
 * Bewusst eng gefasst: nur lesende Anfragen (GET/HEAD) und nur SQLSTATE 22003.
 * Laeuft beim Schreiben ein Wert ueber, soll das weiterhin auffallen.
 *
 * Prioritaet 8: vor Symfonys ErrorListener::logKernelException (Prioritaet 0),
 * sonst landet der Fall trotz 404 weiter als request.CRITICAL im Log.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: 8)]
final class IdOutOfRangeSubscriber
{
    private const NUMERIC_VALUE_OUT_OF_RANGE = '22003';

    public function __invoke(ExceptionEvent $event): void
    {
        if (!$event->getRequest()->isMethodSafe()) {
            return;
        }

        $fehler = $event->getThrowable();

        while (null !== $fehler && !$fehler instanceof DriverException) {
            $fehler = $fehler->getPrevious();
        }

        if (null === $fehler || self::NUMERIC_VALUE_OUT_OF_RANGE !== $fehler->getSQLState()) {
            return;
        }

        $event->setThrowable(new NotFoundHttpException('Nicht gefunden.', $event->getThrowable()));
    }
}
