<?php declare(strict_types=1);

namespace App\Controller\Profile;

use App\Controller\AbstractController;
use App\Criticalmass\DataExport\UserDataExporter;
use App\Entity\User;
use App\Form\Type\DataExportType;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
class DataExportController extends AbstractController
{
    #[Route('/profile/export', name: 'criticalmass_user_data_export', methods: ['GET', 'POST'], priority: 180)]
    public function exportAction(
        Request $request,
        #[CurrentUser] User $user,
        UserDataExporter $exporter,
        #[Target] RateLimiterFactoryInterface $dataExportLimiter,
    ): Response {
        $form = $this->createForm(DataExportType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!$dataExportLimiter->create((string) $user->getId())->consume()->isAccepted()) {
                $this->addFlash('danger', 'Du hast heute schon dreimal exportiert. Morgen geht es wieder.');

                return $this->redirectToRoute('criticalmass_user_data_export');
            }

            $response = new BinaryFileResponse($exporter->export($user));
            $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, sprintf('criticalmass-daten-%s.zip', (new \DateTimeImmutable())->format('Y-m-d')));
            $response->headers->set('Content-Type', 'application/zip');
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
            $response->deleteFileAfterSend();

            return $response;
        }

        return $this->render('Profile/export.html.twig', ['form' => $form->createView()]);
    }
}
