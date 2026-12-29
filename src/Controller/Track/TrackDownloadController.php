<?php declare(strict_types=1);

namespace App\Controller\Track;

use League\Flysystem\FilesystemOperator;
use App\Controller\AbstractController;
use App\Entity\Track;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class TrackDownloadController extends AbstractController
{
    #[IsGranted('edit', 'track')]
    #[Route('/track/download/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_track_download', priority: 270)]
    public function downloadAction(Track $track, FilesystemOperator $trackFilesystem): Response
    {
        $trackFilename = (string) $track->getTrackFilename();

        // Zu einigen alten Tracks gibt es keine Datei mehr.
        if ('' === $trackFilename || !$trackFilesystem->fileExists($trackFilename)) {
            throw $this->createNotFoundException();
        }

        $filename = $this->generateHumanFriendlyFilename($track);

        return new Response($trackFilesystem->read($trackFilename), Response::HTTP_OK, [
            'Content-Type' => 'application/gpx+xml',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $filename,
                (string) preg_replace('/[^\x20-\x7E]|%/', '_', $filename),
            ),
        ]);
    }

    private function generateHumanFriendlyFilename(Track $track): string
    {
        $filename = sprintf(
            'Critical Mass %s %s.gpx',
            $track->getRide()->getCity()->getCity(),
            $track->getRide()->getDateTime()->format('Y-m-d')
        );

        // Schrägstriche lehnt makeDisposition() ab, Steuerzeichen gehören in keinen Header.
        return (string) preg_replace('~[\x00-\x1F\x7F/\\\\]~', ' ', $filename);
    }
}
