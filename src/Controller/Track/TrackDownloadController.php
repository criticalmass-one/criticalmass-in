<?php declare(strict_types=1);

namespace App\Controller\Track;

use App\Controller\AbstractController;
use App\Entity\Track;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class TrackDownloadController extends AbstractController
{
    #[IsGranted('download', 'track')]
    #[Route('/track/download/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_track_download', priority: 270)]
    public function downloadAction(
        Track $track,
        #[Autowire('%upload_destination.track%')] string $trackDirectory,
    ): BinaryFileResponse {
        $path = sprintf('%s/%s', $trackDirectory, $track->getTrackFilename());

        if (!is_file($path)) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($path, public: false);
        $response->headers->set('Content-Type', 'application/gpx+xml');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Disposition', $this->contentDisposition($track));

        return $response;
    }

    private function contentDisposition(Track $track): string
    {
        $ride = $track->getRide();
        $city = $ride->getCity();
        $dateTime = $ride->getDateTime();
        $date = $dateTime ? (clone $dateTime)->setTimezone(new \DateTimeZone($city->getTimezone()))->format('Y-m-d') : $track->getId();

        // Schrägstriche und Prozentzeichen lehnt HeaderUtils ab.
        $filename = str_replace(['/', '\\', '%'], '-', sprintf('Critical Mass %s %s.gpx', $city->getCity(), $date));
        $fallback = (string) preg_replace('/[^\x20-\x7e]/', '_', $filename);

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $fallback);
    }
}
