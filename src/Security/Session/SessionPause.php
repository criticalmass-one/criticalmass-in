<?php declare(strict_types=1);

namespace App\Security\Session;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Gibt die Sitzung frei, solange eine Anfrage rechnet oder auf einen Dienst wartet.
 *
 * Die Sitzung liegt in einer Datei und bleibt sonst bis zum Ende der Anfrage gesperrt;
 * alle anderen Anfragen des Kontos warteten mit.
 *
 * Am Ende der Anfrage schreibt Symfony die Anmeldung in die Sitzung zurueck und oeffnet
 * sie dafuer neu. Hat sich das Konto inzwischen abgemeldet, gibt es die alte Sitzung
 * nicht mehr; PHP vergaebe eine neue Nummer, und die Anmeldung landete darin. Deshalb
 * oeffnet diese Klasse die Sitzung selbst wieder und sieht nach.
 */
final readonly class SessionPause
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     *
     * @throws AccessDeniedHttpException wenn die Sitzung inzwischen beendet wurde
     * @throws \Throwable               was $work wirft
     */
    public function during(Request $request, callable $work): mixed
    {
        if (!$request->hasSession() || !$request->getSession()->isStarted()) {
            return $work();
        }

        $session = $request->getSession();
        $sessionId = $session->getId();
        $session->save();

        try {
            return $work();
        } finally {
            // Auch wenn $work scheitert: Die Fehlerantwort schreibt die Sitzung ebenso.
            $session->start();

            if ($session->getId() !== $sessionId) {
                $this->tokenStorage->setToken(null);
                $session->invalidate();

                throw new AccessDeniedHttpException('The session has ended.');
            }
        }
    }
}
