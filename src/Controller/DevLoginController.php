<?php declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class DevLoginController extends AbstractController
{
    #[Route('/dev/login/{email}', name: 'dev_login', priority: 200)]
    public function devLogin(
        string $email,
        ManagerRegistry $managerRegistry,
        Security $security,
    ): Response {
        if ('dev' !== $this->getParameter('kernel.environment')) {
            throw new NotFoundHttpException();
        }

        $user = $managerRegistry->getRepository(User::class)->findOneBy(['email' => $email]);

        if (!$user) {
            throw new NotFoundHttpException(sprintf('User with email "%s" not found.', $email));
        }

        // Der Anmeldelink fuehrt seit der Bestaetigungsseite nicht mehr direkt
        // hinein; hier, nur in dev, ohne Zwischenschritt anmelden.
        $security->login($user, 'login_link', 'main');

        return $this->redirectToRoute('criticalmass_user_usermanagement');
    }
}
