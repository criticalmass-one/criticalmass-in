<?php declare(strict_types=1);

namespace App\Controller\Track;

use App\Controller\AbstractController;
use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Entity\Track;
use App\Event\Track\TrackTrimmedEvent;
use App\Form\Type\TrackRangeType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class TrackRangeController extends AbstractController
{
    #[IsGranted('edit', 'track')]
    #[Route('/track/range/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_track_range', priority: 270)]
    public function rangeAction(
        Request $request,
        Track $track,
        GpxServiceInterface $gpxService,
        EventDispatcherInterface $eventDispatcher,
        EntityManagerInterface $entityManager,
        #[Target] RateLimiterFactoryInterface $trackEditLimiter,
        #[Autowire('%upload_destination.track%')] string $trackDirectory,
    ): Response {
        $form = $this->createForm(TrackRangeType::class, $track);

        if (Request::METHOD_POST === $request->getMethod()) {
            $this->throttle($trackEditLimiter);

            return $this->rangePostAction($request, $track, $form, $eventDispatcher, $entityManager);
        }

        if (!is_file(sprintf('%s/%s', $trackDirectory, $track->getTrackFilename()))) {
            throw $this->createNotFoundException();
        }

        return $this->rangeGetAction($track, $form, $gpxService);
    }

    protected function rangeGetAction(
        Track $track,
        FormInterface $form,
        GpxServiceInterface $gpxService
    ): Response {
        $latLngList = $gpxService->generateSimpleLatLngList($track);

        return $this->render('Track/range.html.twig', [
            'form' => $form->createView(),
            'track' => $track,
            'latLngList' => $latLngList,
        ]);
    }

    protected function rangePostAction(
        Request $request,
        Track $track,
        FormInterface $form,
        EventDispatcherInterface $eventDispatcher,
        EntityManagerInterface $entityManager,
    ): Response {
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var Track $track */
            $track = $form->getData();

            $track
                // assure that end point does not exceed number of points due to round problems in javascript
                ->setEndPoint(min($track->getEndPoint(), $track->getPoints()))
                // this may not be done in TrackEventSubscriber as the events are sometimes triggered automatically
                ->setReviewed(true)
            ;

            // Alles oder nichts: Der Subscriber flusht unterwegs mehrmals. Scheiterte
            // ein spaeterer Schritt, war der neue Bereich schon gespeichert, Strecke,
            // Zeiten und Polylinien aber nicht (so bei Track 2262 und 2269).
            $entityManager->wrapInTransaction(static function () use ($eventDispatcher, $track): void {
                $eventDispatcher->dispatch(new TrackTrimmedEvent($track), TrackTrimmedEvent::NAME);
            });
        }

        return $this->redirectToRoute('caldera_criticalmass_track_list');
    }
}
