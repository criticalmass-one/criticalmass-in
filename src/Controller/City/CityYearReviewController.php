<?php declare(strict_types=1);

namespace App\Controller\City;

use App\Controller\AbstractController;
use App\Criticalmass\Embed\RenderedImageCache;
use App\Criticalmass\SeoPage\SeoPageInterface;
use App\Criticalmass\YearReview\CityYearReviewBuilder;
use App\Criticalmass\YearReview\CityYearReviewImageRenderer;
use App\Entity\City;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class CityYearReviewController extends AbstractController
{
    private const int MAX_AGE = 3600;

    #[Route('/{citySlug}/jahr', name: 'caldera_criticalmass_city_year_review_latest', methods: ['GET'], priority: 100)]
    public function latestAction(City $city, CityYearReviewBuilder $builder): RedirectResponse
    {
        $years = $builder->yearsWithRides($city);
        $currentYear = (int) (new \DateTimeImmutable('now', new \DateTimeZone($city->getTimezone() ?: 'Europe/Berlin')))->format('Y');
        $pastYears = array_filter($years, static fn (int $year): bool => $year <= $currentYear);

        if (!$pastYears) {
            throw $this->createNotFoundException();
        }

        return $this->redirectToRoute('caldera_criticalmass_city_year_review', [
            'citySlug' => $city->getMainSlugString(),
            'year' => max($pastYears),
        ]);
    }

    #[Route('/{citySlug}/jahr/{year}', name: 'caldera_criticalmass_city_year_review', requirements: ['year' => '\d{4}'], methods: ['GET'], priority: 100)]
    public function showAction(City $city, int $year, CityYearReviewBuilder $builder, SeoPageInterface $seoPage): Response
    {
        $review = $builder->build($city, $year) ?? throw $this->createNotFoundException();

        $seoPage
            ->setTitle(sprintf('%s %d', $city->getTitle() ?: 'Critical Mass ' . $city->getCity(), $year))
            ->setDescription(sprintf('Das Jahr %d der Critical Mass %s: %d Touren', $year, $city->getCity(), $review->rideCount()));

        $response = $this->render('City/YearReview/show.html.twig', [
            'city' => $city,
            'review' => $review,
        ]);
        $response->setPublic();
        $response->setMaxAge(self::MAX_AGE);
        // Page frame and design depend on the visitor's cookies.
        $response->setVary('Cookie');

        return $response;
    }

    #[Route('/{citySlug}/jahr/{year}.png', name: 'caldera_criticalmass_city_year_review_image', requirements: ['year' => '\d{4}'], methods: ['GET'], priority: 100)]
    public function imageAction(Request $request, City $city, int $year, CityYearReviewBuilder $builder, CityYearReviewImageRenderer $renderer, RenderedImageCache $imageCache): Response
    {
        // Der Rueckblick selbst kostet mehr Abfragen als das Bild; beides entfaellt, solange es gemerkt ist.
        $image = $imageCache->get($request, sprintf('jahr-%d-%d-%s', $city->getId(), $year, $city->getTitle()), function () use ($builder, $city, $year, $renderer): string {
            return $renderer->render($builder->build($city, $year) ?? throw $this->createNotFoundException());
        });

        $response = new Response($image, Response::HTTP_OK, ['Content-Type' => 'image/png']);
        $response->setPublic();
        $response->setMaxAge(self::MAX_AGE);
        $response->setEtag(md5($image));
        $response->isNotModified($request);

        return $response;
    }
}
