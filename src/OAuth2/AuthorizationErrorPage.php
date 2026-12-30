<?php declare(strict_types=1);

namespace App\OAuth2;

use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Die Seite, auf der eine abgelehnte Autorisierung endet. Clients registrieren sich
 * selbst; zu ihrer Adresse geht es nur nach einer Entscheidung auf der Consent-Seite,
 * die den Ziel-Host nennt.
 */
final readonly class AuthorizationErrorPage
{
    public function __construct(private Environment $twig)
    {
    }

    public function render(string $message): Response
    {
        return new Response(
            $this->twig->render('OAuth2/error.html.twig', ['message' => $message]),
            Response::HTTP_BAD_REQUEST,
            ['Cache-Control' => 'no-store, private'],
        );
    }
}
