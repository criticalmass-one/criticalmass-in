<?php declare(strict_types=1);

namespace App\Controller\Track;

use App\Criticalmass\Geo\TrackFile\TrackFileNormalizer;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\Upload\Quota\UploadQuota;
use App\Event\Track\TrackUploadedEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormInterface;
use App\Controller\AbstractController;
use App\Entity\Ride;
use App\Entity\Track;
use App\Entity\User;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Doctrine\ORM\EntityManagerInterface;
use Vich\UploaderBundle\Form\Type\VichFileType;
use Vich\UploaderBundle\Handler\UploadHandler;

class TrackUploadController extends AbstractController
{
    #[IsGranted('ROLE_USER')]
    #[Route(
        '/{citySlug}/{rideIdentifier}/addtrack',
        name: 'caldera_criticalmass_track_upload',
        priority: 270
    )]
    public function uploadAction(
        Request $request,
        EventDispatcherInterface $eventDispatcher,
        ObjectRouterInterface $objectRouter,
        Ride $ride,
        TrackFileNormalizer $trackFileNormalizer,
        #[Target] RateLimiterFactoryInterface $uploadLimiter,
        EntityManagerInterface $entityManager,
        UploadHandler $uploadHandler,
        UploadQuota $uploadQuota,
    ): Response {
        $track = new Track();

        // Die Datei wird geprüft, bevor irgendetwas umgewandelt oder gespeichert wird:
        // ValidTrackFile wandelt FIT, TCX und .gz dafür selbst in GPX.
        $form = $this->createFormBuilder($track, [
                'validation_groups' => ['Default', Track::VALIDATION_GROUP_UPLOAD],
            ])
            ->setAction($objectRouter->generate($ride, 'caldera_criticalmass_track_upload'))
            ->add('trackFile', VichFileType::class)
            ->getForm();

        if ($request->isMethod(Request::METHOD_POST)) {
            // Derselbe Begrenzer wie beim Sammel-Upload (/upload/file): Jede Datei wird
            // gelesen, umgewandelt und ausgewertet, das kostet Rechenzeit.
            $user = $this->getUser();
            $limiterKey = $user instanceof User ? 'user-' . $user->getId() : 'user-' . $user?->getUserIdentifier();

            if (false === $uploadLimiter->create($limiterKey)->consume()->isAccepted()) {
                $response = $this->renderUploadForm($ride, $form, 'Zu viele Uploads in kurzer Zeit. Bitte warte einen Moment.');
                $response->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS);

                return $response;
            }

            return $this->uploadPostAction($request, $eventDispatcher, $objectRouter, $track, $ride, $form, $trackFileNormalizer, $entityManager, $uploadHandler, $uploadQuota);
        }

        return $this->renderUploadForm($ride, $form);
    }

    public function uploadPostAction(Request $request, EventDispatcherInterface $eventDispatcher, ObjectRouterInterface $objectRouter, Track $track, Ride $ride, FormInterface $form, TrackFileNormalizer $trackFileNormalizer, EntityManagerInterface $entityManager, UploadHandler $uploadHandler, UploadQuota $uploadQuota): Response
    {
        $form->handleRequest($request);

        if (!$form->isSubmitted()) {
            return $this->renderUploadForm($ride, $form);
        }

        if (!$form->isValid()) {
            return $this->renderUploadForm($ride, $form, $this->collectErrorMessage($form));
        }

        /** @var Track $track */
        $track = $form->getData();

        $uploadedFile = $track->getTrackFile();

        try {
            $source = $this->normaliseToGpx($track, $trackFileNormalizer);
        } catch (\RuntimeException $e) {
            return $this->renderUploadForm($ride, $form, sprintf('Die Datei konnte nicht gelesen werden: %s', $e->getMessage()));
        }

        $gpxFile = $track->getTrackFile();

        try {
            $user = $this->getUser();
            $bytes = (int) $gpxFile?->getSize();

            if ($user instanceof User && $uploadQuota->isExhausted($user, $bytes)) {
                $response = $this->renderUploadForm($ride, $form, UploadQuota::MESSAGE_EXHAUSTED);
                $response->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS);

                return $response;
            }

            $track
                ->setRide($ride)
                ->setUser($this->getUser())
                ->setUsername($this->getUser()->getUsername())
                ->setSource($source);

            // Alles oder nichts: Der Track wird gespeichert, bevor TrackUploadedEvent die Datei
            // auswertet. Scheiterte die Auswertung, blieb vorher ein halber Track ohne Strecke,
            // Polylinien und Punktliste stehen, dessen Seite die Datei bei jedem Aufruf neu las.
            // Bricht PHP ganz ab (memory_limit), schließt die Verbindung ohne COMMIT und
            // PostgreSQL verwirft die Transaktion ebenso.
            try {
                $entityManager->wrapInTransaction(static function (EntityManagerInterface $entityManager) use ($track, $eventDispatcher): void {
                    $entityManager->persist($track);
                    $entityManager->flush();

                    $eventDispatcher->dispatch(new TrackUploadedEvent($track), TrackUploadedEvent::NAME);
                });
            } catch (\Throwable $exception) {
                // Die Datei hat Vich beim persist() schon abgelegt; ohne Zeile gehört sie zu nichts.
                $uploadHandler->remove($track, 'trackFile');

                throw $exception;
            }

            if ($user instanceof User) {
                $uploadQuota->record($user, $bytes);
            }

            return $this->redirect($objectRouter->generate($track));
        } finally {
            // Vich hat die umgewandelte Datei kopiert; die temporäre bliebe sonst liegen.
            if (null !== $gpxFile && $gpxFile !== $uploadedFile) {
                @unlink($gpxFile->getPathname());
            }
        }
    }

    private function renderUploadForm(Ride $ride, FormInterface $form, ?string $errorMessage = null): Response
    {
        return $this->render('Track/upload.html.twig', [
            'form' => $form->createView(),
            'ride' => $ride,
            'errorMessage' => $errorMessage,
        ]);
    }

    private function collectErrorMessage(FormInterface $form): ?string
    {
        $messages = [];

        foreach ($form->getErrors(true) as $error) {
            $messages[] = $error->getMessage();
        }

        return [] === $messages ? null : implode(' ', array_unique($messages));
    }

    /**
     * FIT, TCX und gepackte Dateien werden durch GPX ersetzt, damit der Rest der
     * Verarbeitung (Vich-Speicher, Auswertung) genau wie bei einem GPX-Upload läuft.
     *
     * Umgewandelt hat die Datei schon ValidTrackFile; der Normalizer gibt dessen Ergebnis
     * zurück, statt sie ein zweites Mal zu parsen.
     *
     * @throws \RuntimeException wenn die Datei nicht umgewandelt werden kann
     */
    private function normaliseToGpx(Track $track, TrackFileNormalizer $trackFileNormalizer): string
    {
        $uploadedFile = $track->getTrackFile();

        if (!$uploadedFile instanceof UploadedFile) {
            return Track::TRACK_SOURCE_GPX;
        }

        $originalName = (string) $uploadedFile->getClientOriginalName();
        $normalized = $trackFileNormalizer->normalize($uploadedFile->getPathname(), $originalName);

        if (!$normalized->isConverted()) {
            return Track::TRACK_SOURCE_GPX;
        }

        $temporaryGpxPath = tempnam(sys_get_temp_dir(), 'track2gpx');

        if (false === $temporaryGpxPath) {
            throw new \RuntimeException('Für die Umwandlung fehlt eine temporäre Datei.');
        }

        file_put_contents($temporaryGpxPath, $normalized->gpxXml);

        $baseName = preg_replace('/\.gz$/i', '', $originalName);
        $gpxFilename = pathinfo((string) $baseName, PATHINFO_FILENAME) . '.gpx';

        $track->setTrackFile(new UploadedFile($temporaryGpxPath, $gpxFilename, 'application/gpx+xml', null, true));

        return 'fit' === $normalized->format ? Track::TRACK_SOURCE_FIT : Track::TRACK_SOURCE_GPX;
    }
}
