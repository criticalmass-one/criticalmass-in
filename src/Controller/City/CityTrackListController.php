<?php declare(strict_types=1);

namespace App\Controller\City;

use App\Controller\AbstractController;
use App\Criticalmass\Util\PageNumber;
use App\Entity\City;
use App\Entity\Track;
use Knp\Component\Pager\PaginatorInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class CityTrackListController extends AbstractController
{
    #[Route('/{citySlug}/tracks', name: 'caldera_criticalmass_city_listtracks', priority: 100)]
    public function listTracksAction(Request $request, City $city, ManagerRegistry $registry, PaginatorInterface $paginator): Response
    {
        // Was die Administration ausgeblendet hat, blendet sie von hier wieder ein.
        $query = $registry->getRepository(Track::class)->findByCityQuery($city, 'DESC', $this->isGranted('ROLE_ADMIN'));

        $pagination = $paginator->paginate(
            $query,
            PageNumber::fromRequest($request),
            12
        );

        return $this->render('City/track_list.html.twig', [
            'city' => $city,
            'pagination' => $pagination,
        ]);
    }
}
