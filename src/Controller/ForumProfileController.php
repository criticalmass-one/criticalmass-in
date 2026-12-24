<?php declare(strict_types=1);

namespace App\Controller;

use App\Criticalmass\Util\PageNumber;
use App\Entity\User;
use App\Repository\PostRepository;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Was jemand im Forum geschrieben hat. Eine allgemeine Profilseite gibt es in der
 * Anwendung nicht — diese Seite bleibt bewusst auf das Forum beschränkt.
 */
class ForumProfileController extends AbstractController
{
    #[Route('/forum/user/{username}', name: 'caldera_criticalmass_forum_profile', priority: 240)]
    public function showAction(
        Request $request,
        PaginatorInterface $paginator,
        PostRepository $postRepository,
        #[MapEntity(expr: 'repository.findOneByUsernameOldestFirst(username)')] User $user
    ): Response {
        $posts = $paginator->paginate(
            $postRepository->queryForumPostsByUser($user),
            PageNumber::fromRequest($request),
            BoardController::POSTS_PER_PAGE
        );

        $response = $this->render('Forum/profile.html.twig', [
            'forumUser' => $user,
            'posts' => $posts,
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
