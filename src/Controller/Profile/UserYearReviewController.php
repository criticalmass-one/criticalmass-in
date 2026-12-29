<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Criticalmass\YearReview\UserYearReviewBuilder;
use App\Criticalmass\YearReview\UserYearReviewImageRenderer;
use App\Entity\User;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Persönlicher Jahresrückblick — nur für den angemeldeten Nutzer selbst.
 */
#[IsGranted('ROLE_USER')]
class UserYearReviewController extends AbstractController
{
    #[Route('/profile/jahr', name: 'criticalmass_user_year_review_latest', methods: ['GET'], priority: 180)]
    public function latestAction(#[CurrentUser] User $user, UserYearReviewBuilder $builder): RedirectResponse
    {
        $currentYear = (int) (new \DateTimeImmutable())->format('Y');
        $years = array_filter($builder->years($user), static fn (int $year): bool => $year <= $currentYear);

        if (!$years) {
            return $this->redirectToRoute('criticalmass_user_participation_list');
        }

        return $this->redirectToRoute('criticalmass_user_year_review', ['year' => max($years)]);
    }

    #[Route('/profile/jahr/{year}', name: 'criticalmass_user_year_review', requirements: ['year' => '\d{4}'], methods: ['GET'], priority: 180)]
    public function showAction(#[CurrentUser] User $user, int $year, UserYearReviewBuilder $builder): Response
    {
        $review = $builder->build($user, $year) ?? throw $this->createNotFoundException();

        $response = $this->render('Profile/YearReview/show.html.twig', ['review' => $review]);
        $response->setPrivate();
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    #[Route('/profile/jahr/{year}.png', name: 'criticalmass_user_year_review_image', requirements: ['year' => '\d{4}'], methods: ['GET'], priority: 180)]
    public function imageAction(#[CurrentUser] User $user, int $year, UserYearReviewBuilder $builder, UserYearReviewImageRenderer $renderer): Response
    {
        $review = $builder->build($user, $year) ?? throw $this->createNotFoundException();

        $response = new Response($renderer->render($review, (string) $user->getUsername()));
        $response->headers->set('Content-Type', 'image/png');
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
