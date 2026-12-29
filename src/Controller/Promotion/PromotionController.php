<?php declare(strict_types=1);

namespace App\Controller\Promotion;

use MalteHuebner\DataQueryBundle\DataQueryManager\DataQueryManagerInterface;
use MalteHuebner\DataQueryBundle\RequestParameterList\QueryStringToListConverter;
use App\Criticalmass\RideMap\RideMapProvider;
use App\Entity\Promotion;
use App\Entity\Ride;
use App\Repository\CityRepository;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class PromotionController extends AbstractController
{
    public function __construct(private readonly CityRepository $cityRepository)
    {
    }

    #[Route(
        '/promotion/{promotionSlug}',
        name: 'caldera_criticalmass_promotion_show',
        priority: 320
    )]
    public function showAction(
        #[MapEntity(mapping: ['promotionSlug' => 'slug'])] Promotion $promotion,
        DataQueryManagerInterface $dataQueryManager,
    ): Response
    {
        return $this->render('Promotion/index.html.twig', [
            'promotion' => $promotion,
            'rideList' => $this->rides($promotion, $dataQueryManager),
        ]);
    }

    /** Die Touren der Karte, bewusst ausserhalb von /api. Welche es sind, steht an der Promotion, nicht in der Adresse. */
    #[Route(
        '/map/promotions/{promotionSlug}',
        name: 'caldera_criticalmass_promotion_map_data',
        methods: ['GET'],
        priority: 280
    )]
    public function mapDataAction(
        #[MapEntity(mapping: ['promotionSlug' => 'slug'])] Promotion $promotion,
        DataQueryManagerInterface $dataQueryManager,
        RideMapProvider $rideMapProvider,
    ): JsonResponse {
        if (!$promotion->hasMap()) {
            throw $this->createNotFoundException();
        }

        $markers = $rideMapProvider->markers($this->rides($promotion, $dataQueryManager));

        return (new JsonResponse($markers, headers: ['X-Robots-Tag' => 'noindex']))->setPublic()->setMaxAge(120);
    }

    /** @return array<Ride> */
    private function rides(Promotion $promotion, DataQueryManagerInterface $dataQueryManager): array
    {
        $rides = $dataQueryManager->query(QueryStringToListConverter::convert($promotion->getQuery()), Ride::class);

        // Staedte in einer Abfrage laden statt je Tour eine; das Ergebnis fuellt die Proxys.
        $this->cityRepository->findBy(['id' => array_unique(array_map(static fn (Ride $ride): ?int => $ride->getCity()?->getId(), $rides))]);

        return $rides;
    }
}
