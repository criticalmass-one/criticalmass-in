<?php declare(strict_types=1);

namespace App\Controller\CityCycle;

use App\Controller\AbstractController;
use App\Criticalmass\City\CityVisibility;
use App\Entity\CityCycle;
use App\Entity\Ride;
use App\Entity\User;
use App\Form\Type\ExecuteCityCycleType;
use App\Model\RideGenerator\CycleExecutable;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class CityCycleExecuteController extends AbstractController
{
    /**
     * Der Speichern-Schritt bekommt den Zeitraum der Vorschau als Zeitstempel zurueck.
     * Das Token gilt nur fuer diesen einen Zyklus; der Zeitraum selbst wird erneut
     * gegen die Grenzen aus CycleExecutable geprueft (F9).
     */
    public const string CSRF_TOKEN_PREFIX = 'citycycle_execute_';

    private HttpClientInterface $httpClient;
    private string $rideGeneratorBaseUrl;

    /** @var array<string, string> */
    private array $rideGeneratorAuthHeaders;

    public function __construct(
        HttpClientInterface $httpClient,
        string $criticalmassRideGeneratorUrl,
        #[\SensitiveParameter] string $criticalmassRideGeneratorToken,
        #[Target] private readonly RateLimiterFactoryInterface $cycleExecuteLimiter,
        private readonly CityVisibility $cityVisibility,
    ) {
        $this->httpClient = $httpClient;
        $this->rideGeneratorBaseUrl = rtrim($criticalmassRideGeneratorUrl, '/');
        $this->rideGeneratorAuthHeaders = '' === $criticalmassRideGeneratorToken ? [] : ['X-API-Token' => $criticalmassRideGeneratorToken];
    }

    #[IsGranted('ROLE_USER')]
    #[IsGranted('edit', 'cityCycle')]
    #[Route('/{citySlug}/cycles/{id}/execute', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_citycycle_execute', priority: 80)]
    public function executeAction(
        Request $request,
        CityCycle $cityCycle,
        SerializerInterface $serializer
    ): Response {
        $this->cityVisibility->denyUnlessVisible($cityCycle->getCity());

        $now = new \DateTime();

        $executeable = new CycleExecutable();
        $executeable
            ->setCityCycle($cityCycle)
            ->setCitySlug($cityCycle->getCity()->getMainSlug()->getSlug())
            ->setFromDate((clone $now)->modify('first day of this month')->setTime(0, 0))
            ->setUntilDate((clone $now)->modify('+6 months')->modify('last day of this month')->setTime(23, 59, 59));

        $form = $this->createForm(ExecuteCityCycleType::class, $executeable);
        $form->add('submit', SubmitType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!$this->consumeExecuteToken()) {
                $this->addFlash('danger', 'Du hast in der letzten Zeit sehr viele Touren erzeugt. Bitte versuche es später noch einmal.');

                return $this->redirectToExecute($cityCycle);
            }

            $rideList = $this->fetchRidePreview($executeable, $serializer);

            return $this->render('CityCycle/execute_preview.html.twig', [
                'cityCycle' => $cityCycle,
                'executeable' => $executeable,
                'dateTimeList' => [],
                'form' => $form->createView(),
                'rideList' => $rideList,
            ]);
        }

        return $this->render('CityCycle/execute_datetime.html.twig', [
            'cityCycle' => $cityCycle,
            'form' => $form->createView(),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[IsGranted('edit', 'cityCycle')]
    #[Route('/{citySlug}/cycles/{id}/execute-persist', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_citycycle_execute_persist', priority: 80)]
    public function executePersistAction(
        Request $request,
        CityCycle $cityCycle,
        SessionInterface $session,
        ManagerRegistry $registry,
        SerializerInterface $serializer,
        ValidatorInterface $validator
    ): Response {
        $this->cityVisibility->denyUnlessVisible($cityCycle->getCity());

        if (
            !$request->isMethod('POST') ||
            !$this->isCsrfTokenValid(self::CSRF_TOKEN_PREFIX . $cityCycle->getId(), (string) $request->request->get('_token'))
        ) {
            return $this->redirectToExecute($cityCycle);
        }

        $fromTimestamp = $request->request->getInt('fromDate');
        $untilTimestamp = $request->request->getInt('untilDate');

        if (0 >= $fromTimestamp || 0 >= $untilTimestamp) {
            return $this->redirectToExecute($cityCycle);
        }

        $executeable = new CycleExecutable();
        $executeable
            ->setFromDate((new \DateTime())->setTimestamp($fromTimestamp))
            ->setUntilDate((new \DateTime())->setTimestamp($untilTimestamp))
            ->setCityCycle($cityCycle)
            ->setCitySlug($cityCycle->getCity()->getMainSlug()->getSlug());

        $violations = $validator->validate($executeable);

        if (0 < count($violations)) {
            $this->addFlash('danger', (string) $violations[0]->getMessage());

            return $this->redirectToExecute($cityCycle);
        }

        if (!$this->consumeExecuteToken()) {
            $this->addFlash('danger', 'Du hast in der letzten Zeit sehr viele Touren erzeugt. Bitte versuche es später noch einmal.');

            return $this->redirectToExecute($cityCycle);
        }

        $rideList = $this->fetchRidePreview($executeable, $serializer);

        $em = $registry->getManager();
        $persisted = 0;

        /** @var Ride $ride */
        foreach ($rideList as $ride) {
            $ride->setCity($cityCycle->getCity());
            $ride->setCycle($cityCycle);
            $ride->setCreatedAt(new \DateTime());

            $errors = $validator->validate($ride);

            if (count($errors) > 0) {
                continue;
            }

            $em->persist($ride);
            ++$persisted;
        }

        $em->flush();

        $session->getFlashBag()->add('success', sprintf('Es wurden %d Touren automatisch angelegt.', $persisted));

        return $this->redirectToRoute('caldera_criticalmass_city_listrides', [
            'citySlug' => $cityCycle->getCity()->getMainSlug()->getSlug(),
            'id' => $cityCycle->getId(),
        ]);
    }

    /**
     * Jede Vorschau fragt den ride-generator, jedes Speichern legt Touren an. Beides
     * zaehlt gegen denselben Eimer je Konto. Admins haben dafuer ohnehin den
     * Konsolenbefehl und sind ausgenommen.
     */
    private function consumeExecuteToken(): bool
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            return true;
        }

        $user = $this->getUser();
        $key = $user instanceof User ? 'user-' . $user->getId() : 'anonymous';

        return $this->cycleExecuteLimiter->create($key)->consume()->isAccepted();
    }

    private function redirectToExecute(CityCycle $cityCycle): Response
    {
        return $this->redirectToRoute('caldera_criticalmass_citycycle_execute', [
            'citySlug' => $cityCycle->getCity()->getMainSlug()->getSlug(),
            'id' => $cityCycle->getId(),
        ]);
    }

    private function fetchRidePreview(CycleExecutable $executeable, SerializerInterface $serializer): array
    {
        $json = $serializer->serialize($executeable, 'json');

        // Ohne Deckel haelt ein haengender Generator einen FPM-Worker unbegrenzt fest.
        $response = $this->httpClient->request('POST', $this->rideGeneratorBaseUrl . '/api/preview', [
            'headers' => ['Content-Type' => 'application/json'] + $this->rideGeneratorAuthHeaders,
            'body' => $json,
            'timeout' => 10,
            'max_duration' => 30,
        ]);

        return $serializer->deserialize($response->getContent(), Ride::class.'[]', 'json', [
            'groups' => ['api-write'],
        ]);
    }
}
