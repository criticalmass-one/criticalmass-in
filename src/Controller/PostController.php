<?php declare(strict_types=1);

namespace App\Controller;

use App\Criticalmass\Forum\ContentWithdrawal;
use App\Criticalmass\Forum\ForumNotifier;
use App\Criticalmass\Forum\OpenThreadTransaction;
use App\Criticalmass\Router\ObjectRouterInterface;
use App\Criticalmass\Router\PostUrlGenerator;
use App\Criticalmass\TextParser\TextParserInterface;
use App\Criticalmass\Image\HiddenPhoto\PhotoViewAccess;
use App\Entity\Photo;
use App\EntityInterface\PostableInterface;
use App\Criticalmass\Util\ClassUtil;
use App\Repository\ForumSubscriptionRepository;
use App\Repository\PostRepository;
use Doctrine\Persistence\ManagerRegistry;
use App\Entity\City;
use App\Entity\ForumSubscription;
use App\Entity\Post;
use App\Entity\Ride;
use App\Entity\Thread;
use App\Entity\User;
use App\EntityInterface\BoardInterface;
use App\Enum\PostKindEnum;
use App\Form\Type\PostType;
use Flagception\Manager\FeatureManagerInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;

class PostController extends AbstractController
{
    public function __construct(
        ManagerRegistry $managerRegistry,
        private readonly ForumNotifier $forumNotifier,
        private readonly ForumSubscriptionRepository $subscriptionRepository,
        private readonly FeatureManagerInterface $featureManager,
        private readonly OpenThreadTransaction $openThreadTransaction,
        #[Target] private readonly RateLimiterFactoryInterface $statusPostLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $forumPostLimiter,
        #[Target] private readonly RateLimiterFactoryInterface $commentPostLimiter,
    ) {
        parent::__construct($managerRegistry);
    }

    /**
     * Legt ein Thema-Abo an, falls noch keines besteht.
     */
    protected function subscribeToThread(Thread $thread, User $user): void
    {
        if (null !== $this->subscriptionRepository->findExisting($user, $thread, null, null, false)) {
            return;
        }

        $subscription = (new ForumSubscription())
            ->setUser($user)
            ->setThread($thread);

        // Der Aufrufer speichert; ein eigenes flush() hier waere das dritte im Ablauf.
        $this->managerRegistry->getManager()->persist($subscription);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/post/write/city/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_timeline_post_write_city', priority: 120)]
    public function writeCityAction(Request $request, City $city, ObjectRouterInterface $objectRouter): Response
    {
        if (!$this->featureManager->isActive('status_posts') || !$city->isEnabled()) {
            throw $this->createNotFoundException();
        }

        return $this->writeAction($request, $city, $objectRouter);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/post/write/ride/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_timeline_post_write_ride', priority: 120)]
    public function writeRideAction(Request $request, Ride $ride, ObjectRouterInterface $objectRouter): Response
    {
        if (!$ride->isOpenForPosts()) {
            throw $this->createNotFoundException('Diese Tour nimmt keine Kommentare an.');
        }

        return $this->writeAction($request, $ride, $objectRouter);
    }

    #[IsGranted('ROLE_USER')]
    // Vor der Fotoseite (170): deren /{citySlug}/{rideIdentifier}/photo/{id} passt auch auf diese Adresse.
    #[Route('/post/write/photo/{id}', requirements: ['id' => '\d+'], name: 'caldera_criticalmass_timeline_post_write_photo', priority: 175)]
    public function writePhotoAction(Request $request, Photo $photo, ObjectRouterInterface $objectRouter, PhotoViewAccess $photoViewAccess): Response
    {
        // Kommentieren nur, was man sehen darf, und nie Ausgeblendetes: Ein
        // Kommentar holte das Vorschaubild sonst auf Timeline und Startseite
        // zurueck (F13). 404 wie bei der Fotoseite, damit nichts verraet, dass
        // es das Foto gibt.
        if (!$photo->isOpenForPosts() || !$photoViewAccess->mayView($photo)) {
            throw $this->createNotFoundException();
        }

        return $this->writeAction($request, $photo, $objectRouter);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/post/write/thread/{threadSlug}', name: 'caldera_criticalmass_timeline_post_write_thread', priority: 120)]
    public function writeThreadAction(
        Request $request,
        ObjectRouterInterface $objectRouter,
        ?Thread $thread = null
    ): Response {
        // Ein zurueckgezogenes Thema, oder eines in einem abgeschalteten Board oder
        // einer abgeschalteten Stadt, nimmt keine Antworten an -- sonst gingen dazu
        // weiter Mails an alle Abonnenten (Sicherheitspruefung F26). 404 wie auf
        // der Themenseite (BoardController::denyWithdrawnThread()).
        if (null === $thread || !$thread->isOpenForPosts()) {
            throw $this->createNotFoundException('Dieses Thema gibt es nicht mehr.');
        }

        return $this->writeAction($request, $thread, $objectRouter);
    }

    /**
     * Gemeinsamer Teil der write*Action()-Methoden, ohne eigene Route. Die fruehere
     * Route /post/write loeste das Ziel per ?threadSlug= ueber den
     * ThreadValueResolver auf und ging so an IsGranted und an den Pruefungen der
     * einzelnen Aktionen vorbei (zurueckgezogene Themen, ausgeblendete Fotos,
     * Schalter status_posts).
     */
    protected function writeAction(Request $request, PostableInterface $postable, ObjectRouterInterface $objectRouter): Response
    {
        $post = $this->createPostForPostable($postable);
        $form = $this->getPostForm($postable, $post);

        if ($request->isMethod(Request::METHOD_POST)) {
            return $this->addPostAction($request, $form, $post, $postable, $objectRouter);
        } else {
            return $this->addGetAction($request, $form, $post, $postable, $objectRouter);
        }
    }

    protected function addGetAction(Request $request, FormInterface $form, Post $post, PostableInterface $postable, ObjectRouterInterface $objectRouter): Response
    {
        return $this->render('Post/write.html.twig', [
            'form' => $form->createView(),
            'post' => $post,
        ]);
    }

    protected function addPostAction(Request $request, FormInterface $form, Post $post, PostableInterface $postable, ObjectRouterInterface $objectRouter): Response
    {
        // Das Template blendet das Formular bei geschlossenen Themen aus; hier wird
        // der direkte POST abgewiesen, der daran vorbeigeht.
        if ($postable instanceof Thread && $postable->isLocked()) {
            throw $this->createAccessDeniedException('Dieses Thema ist geschlossen und nimmt keine Antworten mehr an.');
        }

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em = $this->managerRegistry->getManager();
            $postableUrl = $objectRouter->generate($postable);

            /** @var User $author */
            $author = $this->getUser();

            if (PostKindEnum::STATUS === $post->getKind()
                && !$this->statusPostLimiter->create((string) $author->getId())->consume()->isAccepted()) {
                $this->addFlash('danger', 'Du hast in der letzten Stunde schon einige Beiträge geschrieben. Bitte versuche es später noch einmal.');

                return $this->redirect($postableUrl);
            }

            if ($postable instanceof Thread
                && !$this->forumPostLimiter->create((string) $author->getId())->consume()->isAccepted()) {
                $this->addFlash('danger', 'Du hast in der letzten Stunde schon viele Beiträge im Forum geschrieben. Bitte versuche es später noch einmal.');

                return $this->redirect($postableUrl);
            }

            if (($postable instanceof Ride || $postable instanceof Photo)
                && !$this->commentPostLimiter->create((string) $author->getId())->consume()->isAccepted()) {
                $this->addFlash('danger', 'Du hast in der letzten Stunde schon viele Kommentare geschrieben. Bitte versuche es später noch einmal.');

                return $this->redirect($postableUrl);
            }

            $post->setUser($author);

            if ($postable instanceof Thread) {
                // Seit der Pruefung oben kann das Thema zurueckgezogen oder geschlossen worden sein.
                if (!$this->openThreadTransaction->write($postable, fn () => $this->appendToThread($postable, $post, $author))) {
                    throw $this->createNotFoundException('Dieses Thema nimmt keine Antworten mehr an.');
                }

                // Erst nach dem Speichern: die Mail verweist auf die Id des Beitrags.
                $this->forumNotifier->notifyAboutPost($post);
            } else {
                $em->persist($post);
                $em->flush();
            }

            if ($postable instanceof City) {
                return $this->redirect(sprintf('%s#post-%d', $postableUrl, $post->getId()));
            }

            return $this->redirect($postableUrl);
        }

        return $this->render('Post/write_failed.html.twig', [
            'form' => $form->createView(),
            'postable' => $postable,
        ]);
    }

    /**
     * Traegt die Antwort samt Zaehlern ein; gespeichert wird beim Aufrufer.
     */
    private function appendToThread(Thread $thread, Post $post, User $author): void
    {
        $this->managerRegistry->getManager()->persist($post);

        $thread
            ->setLastPost($post)
            ->incPostNumber();

        $board = $thread->getBoard() ?? $thread->getCity();

        if ($board instanceof BoardInterface) {
            $board->incPostNumber();
            $board->setLastThread($thread);
        }

        $author->incForumPostCount();

        // Wer antwortet, verfolgt das Thema in aller Regel weiter.
        $this->subscribeToThread($thread, $author);
    }

    /**
     * Die Vorschau rendert serverseitig mit demselben Parser wie der fertige Beitrag.
     * Ein zweiter Markdown-Renderer im Browser wuerde frueher oder spaeter abweichen.
     */
    #[IsGranted('ROLE_USER')]
    #[Route('/post/preview', name: 'caldera_criticalmass_post_preview', methods: ['POST'], priority: 130)]
    public function previewAction(Request $request, TextParserInterface $textParser, ValidatorInterface $validator): Response
    {
        $message = trim((string) $request->request->get('message', ''));

        if ('' === $message) {
            return new Response('<p class="text-muted fst-italic mb-0">Noch nichts geschrieben.</p>');
        }

        $violations = $validator->validatePropertyValue(Post::class, 'text', $message);

        if (0 < count($violations)) {
            return new Response(sprintf('<p class="text-danger mb-0">%s</p>', htmlspecialchars((string) $violations[0]->getMessage())));
        }

        // Ohne Cache: Jede Zwischenfassung eines Entwurfs wuerde sonst eine Datei
        // mit sieben Tagen Lebensdauer hinterlassen, die nie wieder gelesen wird.
        return new Response($textParser->parseWithoutCache($message));
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/post/edit/{postId}', requirements: ['postId' => '\d+'], name: 'caldera_criticalmass_post_edit', priority: 120)]
    public function editAction(
        Request $request,
        PostUrlGenerator $postUrlGenerator,
        #[MapEntity(mapping: ['postId' => 'id'])] Post $post
    ): Response {
        $this->denyAccessUnlessGranted('edit', $post);

        $form = $this->createForm(PostType::class, $post);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var User $editor */
            $editor = $this->getUser();

            $post
                ->setUpdatedAt(new \DateTime())
                ->setUpdatedBy($editor);

            $this->managerRegistry->getManager()->flush();

            $this->addFlash('success', 'Dein Beitrag wurde geändert.');

            return $this->redirect($postUrlGenerator->generate($post));
        }

        return $this->render('Post/edit.html.twig', [
            'post' => $post,
            'form' => $form->createView(),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/post/disable/{postId}', requirements: ['postId' => '\d+'], name: 'caldera_criticalmass_post_disable', methods: ['POST'], priority: 120)]
    public function disableAction(
        Request $request,
        ContentWithdrawal $contentWithdrawal,
        PostUrlGenerator $postUrlGenerator,
        #[MapEntity(mapping: ['postId' => 'id'])] Post $post
    ): Response {
        $this->denyAccessUnlessGranted('delete', $post);

        if (!$this->isCsrfTokenValid('forum-moderate', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges Formular-Token.');
        }

        if (!$contentWithdrawal->withdrawPost($post)) {
            return $this->redirect($postUrlGenerator->generate($post));
        }

        $this->managerRegistry->getManager()->flush();

        $this->addFlash('success', 'Dein Beitrag wurde zurückgezogen.');

        return $this->redirect($postUrlGenerator->generate($post));
    }

    public function listAction(
        PostRepository $postRepository,
        ?int $cityId = null,
        ?int $rideId = null,
        ?int $photoId = null
    ): Response {
        $posts = $postRepository->findEnabledForList($cityId, $rideId, $photoId);

        return $this->render('Post/list.html.twig', ['posts' => $posts]);
    }

    protected function getPostForm(PostableInterface $postable, ?Post $post = null): FormInterface
    {
        if (!$post) {
            $post = new Post();
        }

        return $this->createForm(PostType::class, $post, [
            'action' => $this->generateActionUrl($postable),
        ]);
    }

    protected function generateActionUrl(PostableInterface $postable): string
    {
        $lcShortname = ClassUtil::getLowercaseShortname($postable);

        $routeName = sprintf('caldera_criticalmass_timeline_post_write_%s', $lcShortname);
        $parameter = ['id' => $postable->getId()];

        if ($postable instanceof Thread) {
            $parameter = ['threadSlug' => $postable->getSlug()];
        }

        return $this->generateUrl($routeName, $parameter);
    }

    protected function createPostForPostable(PostableInterface $postable): Post
    {
        $post = new Post();

        $shortname = ClassUtil::getShortname($postable);
        $setMethodName = sprintf('set%s', $shortname);

        $post->$setMethodName($postable);

        // Was an einer Stadt haengt, ist ein Statusbeitrag: Kommentare zur Stadt
        // selbst gab es nur einmal, 2014, und keine Oberflaeche dafuer.
        if ($postable instanceof City) {
            $post->setKind(PostKindEnum::STATUS);
        }

        return $post;
    }
}
