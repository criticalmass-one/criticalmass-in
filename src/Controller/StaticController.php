<?php declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Error\LoaderError;

class StaticController extends AbstractController
{
    #[Route(
        '/content/{slug}',
        name: 'caldera_criticalmass_static_display',
        priority: 10
    )]
    public function displayStaticContentAction(string $slug): Response
    {
        // „Deine persönlichen Daten“ ist in der Datenschutzerklärung aufgegangen.
        if ('gdpr' === $slug) {
            return $this->redirectToRoute('caldera_criticalmass_static_display', ['slug' => 'privacy'], Response::HTTP_MOVED_PERMANENTLY);
        }

        $templateName = sprintf('Static/%s.html.twig', $slug);

        try {
            return $this->render($templateName);
        } catch (LoaderError) {
            throw $this->createNotFoundException(sprintf('There is no content for slug "%s"', $slug));
        }
    }
}
