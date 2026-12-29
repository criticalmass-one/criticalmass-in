<?php declare(strict_types=1);

namespace App\Controller\Track;

use App\Criticalmass\Geo\GpxService\GpxServiceInterface;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Event\Track\TrackTimeEvent;
use App\Controller\AbstractController;
use App\Entity\Track;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\NotNull;

class TrackTimeController extends AbstractController
{
    #[IsGranted('edit', 'track')]
    #[Route(
        '/track/time/{id}',
        requirements: ['id' => '\d+'],
        name: 'caldera_criticalmass_track_time',
        priority: 270
    )]
    public function timeAction(
        Request $request,
        ObjectRouterInterface $objectRouter,
        EventDispatcherInterface $eventDispatcher,
        GpxServiceInterface $gpxService,
        Track $track,
        #[Target] RateLimiterFactoryInterface $trackEditLimiter,
        #[Autowire('%upload_destination.track%')] string $trackDirectory,
    ): Response {
        if (null === $track->getStartDateTime()) {
            throw $this->createNotFoundException();
        }

        // Gespeichert ist UTC, eingegeben wird die Ortszeit der Stadt.
        $timezone = $track->getRide()->getCity()->getTimezone();
        $localStart = (clone $track->getStartDateTime())->setTimezone(new \DateTimeZone($timezone));

        $options = [
            'model_timezone' => $timezone,
            'view_timezone' => $timezone,
            'constraints' => [new NotNull()],
        ];

        $form = $this->createFormBuilder(['startDate' => $localStart, 'startTime' => $localStart])
            ->setAction($objectRouter->generate($track, 'caldera_criticalmass_track_time'))
            ->add('startDate', DateType::class, $options)
            ->add('startTime', TimeType::class, [...$options, 'reference_date' => $localStart])
            ->getForm();

        if (Request::METHOD_POST === $request->getMethod()) {
            $this->throttle($trackEditLimiter);

            if (!is_file(sprintf('%s/%s', $trackDirectory, $track->getTrackFilename()))) {
                throw $this->createNotFoundException();
            }

            return $this->timePostAction($request, $eventDispatcher, $gpxService, $track, $form);
        }

        return $this->timeGetAction($track, $form);
    }

    protected function timeGetAction(Track $track, FormInterface $form): Response
    {
        return $this->render('Track/time.html.twig', [
            'form' => $form->createView(),
            'track' => $track,
        ]);
    }

    protected function timePostAction(
        Request $request,
        EventDispatcherInterface $eventDispatcher,
        GpxServiceInterface $gpxService,
        Track $track,
        FormInterface $form
    ): Response {
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Das Feld zeigt keine Sekunden; die bisherigen bleiben, sonst rückte der Track beim bloßen Speichern.
            $newStart = new \DateTimeImmutable(
                $form->get('startDate')->getData()->format('Y-m-d') . ' ' . $form->get('startTime')->getData()->format('H:i') . $track->getStartDateTime()->format(':s'),
                new \DateTimeZone($track->getRide()->getCity()->getTimezone())
            );

            // In Sekunden: Monate und Tage verschöben die Punkte je nach Monatslänge verschieden weit.
            $seconds = $newStart->getTimestamp() - $track->getStartDateTime()->getTimestamp();
            $interval = new \DateInterval(sprintf('PT%dS', abs($seconds)));
            $interval->invert = $seconds < 0 ? 1 : 0;

            $gpxService->shiftTimeAndSave($track, $interval);

            $eventDispatcher->dispatch(new TrackTimeEvent($track), TrackTimeEvent::NAME);
        }

        return $this->redirectToRoute('caldera_criticalmass_track_list');
    }
}
