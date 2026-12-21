<?php declare(strict_types=1);

namespace App\Controller\Mcp;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Minimaler, per OAuth2-Bearer-Token geschützter Endpunkt unter der mcp-Firewall.
 * Dient als Smoke-Test des Resource-Servers und als Health-Check.
 *
 * Gibt bewusst nichts über das Konto aus: Mailadresse und Rollen sind durch
 * keinen Scope gedeckt, und jeder Client mit irgendeinem Token könnte sie
 * sonst abfragen (Fund F30).
 */
final class McpHealthController extends AbstractController
{
    #[Route('/mcp/health', name: 'mcp_health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        $response = new JsonResponse(['status' => 'ok']);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
