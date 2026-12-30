<?php declare(strict_types=1);

namespace App\Controller\Ride;

use App\Criticalmass\Ical\RideIcalGeneratorInterface;
use App\Criticalmass\Util\AttachmentDisposition;
use App\Entity\Ride;
use App\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class CalendarController extends AbstractController
{
    #[Route(
        '/{citySlug}/{rideIdentifier}/ical',
        name: 'caldera_criticalmass_ride_ical',
        priority: 160
    )]
    public function icalAction(
        RideIcalGeneratorInterface $rideIcalGenerator,
        Ride $ride
    ): Response {
        $content = $rideIcalGenerator
            ->generateForRide($ride)
            ->getSerializedContent();

        $response = new Response($content);

        $response->headers->set('Cache-Control', 'private');
        $response->headers->set('Content-type', 'text/calendar');
        $response->headers->set('Content-Disposition', AttachmentDisposition::create((string) $ride->getTitle(), 'ics'));
        $response->headers->set('Content-length', (string) strlen($content));

        return $response;
    }
}
