<?php declare(strict_types=1);

namespace App\Controller\Track;

use App\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Alte Adresse der Track-Prüfung; leitet auf die gemeinsame Prüfseite um.
 */
class BulkTrackReviewController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route('/trackupload/review', name: 'caldera_criticalmass_track_bulkupload_review', methods: ['GET'], priority: 310)]
    public function listAction(): Response
    {
        // Die Prüfung hochgeladener Tracks liegt auf der gemeinsamen Prüfseite; die alte
        // Adresse bleibt für Lesezeichen erhalten.
        return $this->redirectToRoute('caldera_criticalmass_unified_review');
    }
}
