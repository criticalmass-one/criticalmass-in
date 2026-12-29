<?php declare(strict_types=1);

namespace App\Controller;

use App\Criticalmass\Sitemap\SitemapCache;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * /sitemap.xml und /sitemap.<abschnitt>.xml.
 *
 * Die Routen heissen wie die des PrestaSitemapBundle, weil dessen Generator
 * die Adressen der Abschnitte ueber diese Namen erzeugt. Eingetragen sind sie
 * hier statt ueber die Routendatei des Bundles, weil nur Attribut-Routen eine
 * Prioritaet tragen: Ohne sie faengt /{citySlug} beide Adressen ab.
 */
#[AsController]
final class SitemapController
{
    public function __construct(
        private readonly SitemapCache $sitemapCache,
        #[Autowire(param: 'presta_sitemap.timetolive')]
        private readonly int $ttl,
    ) {
    }

    #[Route(
        '/sitemap.{_format}',
        name: 'PrestaSitemapBundle_index',
        requirements: ['_format' => 'xml'],
        methods: ['GET'],
        priority: 300
    )]
    public function indexAction(): Response
    {
        return $this->respond($this->sitemapCache->index());
    }

    #[Route(
        '/sitemap.{name}.{_format}',
        name: 'PrestaSitemapBundle_section',
        requirements: ['name' => '[a-z]+(_\d+)?', '_format' => 'xml'],
        methods: ['GET'],
        priority: 300
    )]
    public function sectionAction(string $name): Response
    {
        $xml = $this->sitemapCache->section($name);

        if (null === $xml) {
            throw new NotFoundHttpException('Sitemap section not found');
        }

        return $this->respond($xml);
    }

    private function respond(string $xml): Response
    {
        $response = new Response($xml, Response::HTTP_OK, [
            'Content-Type' => 'text/xml; charset=UTF-8',
            // Die Datei selbst gehoert nicht in die Trefferlisten; als Sitemap
            // wird sie trotzdem gelesen.
            'X-Robots-Tag' => 'noindex',
        ]);

        $response->setPublic();
        $response->setMaxAge($this->ttl);

        return $response;
    }
}
