<?php declare(strict_types=1);

namespace App\Controller;

use App\Criticalmass\RateLimit\ClientNetwork;
use App\Criticalmass\Captcha\CaptchaInterface;
use App\Criticalmass\Mail\EmailNormalizer;
use App\Entity\User;
use App\EventSubscriber\SecurityHeadersEventSubscriber;
use App\Form\Type\LoginType;
use App\Notifier\CriticalMassLoginLinkNotification;
use App\Repository\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\LoginLink\LoginLinkDetails;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandlerInterface;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

class LoginController extends AbstractController
{
    use TargetPathTrait;

    public function __construct(
        private readonly CaptchaInterface $captcha
    )
    {

    }

    #[Route('/login', name: 'login', methods: ['GET'], priority: 200)]
    public function login(): Response
    {
       $loginForm = $this->createForm(LoginType::class);

        return $this->render('security/login.html.twig', [
            'login_form' => $loginForm->createView(),
        ]);
    }

    #[Route('/login', name: 'login_perform', methods: ['POST'], priority: 200)]
    public function loginPerform(
        NotifierInterface $notifier,
        LoginLinkHandlerInterface $loginLinkHandler,
        UserRepository $userRepository,
        Request $request,
        #[Target] RateLimiterFactoryInterface $loginLimiter,
        #[Target] RateLimiterFactoryInterface $loginEmailLimiter,
        #[Target] RateLimiterFactoryInterface $loginEmailNewAddressLimiter,
        #[Target] RateLimiterFactoryInterface $loginEmailNewAddressNetworkLimiter,
        #[Target] RateLimiterFactoryInterface $loginEmailNewAddressWideNetworkLimiter,
        #[Target] RateLimiterFactoryInterface $loginEmailNewAddressGlobalLimiter,
        #[Target] RateLimiterFactoryInterface $loginEmailAccountLimiter,
        LoggerInterface $logger,
        #[Autowire('%notification.mail.sender_address%')] string $senderAddress
    ): Response {
        $limiter = $loginLimiter->create(ClientNetwork::of($request));

        if (false === $limiter->consume()->isAccepted()) {
            $this->addFlash('error', 'Zu viele Login-Versuche. Bitte versuche es später erneut.');

            return $this->redirectToRoute('login');
        }

        $form = $this->createForm(LoginType::class);
        $form->handleRequest($request);

        $captchaValid = $this->captcha->checkCaptcha($request);

        if (!$captchaValid) {
            return $this->redirectToRoute('login');
        }

        if ($form->isSubmitted() && !$form->isValid()) {
            $this->addFlash('error', 'Bitte gib eine gültige E-Mail-Adresse an.');

            return $this->redirectToRoute('login');
        }

        if ($form->isSubmitted()) {
            $data = $form->getData();
            $typed = trim((string) $data['email']);

            // Anmeldelinks gibt es nur fuer Adressen, nie fuer die Ersatzkennung
            // eines Kontos ohne Adresse (User::getUserIdentifier()).
            if (!str_contains($typed, '@')) {
                $this->addFlash('error', 'Bitte gib eine gültige E-Mail-Adresse an.');

                return $this->redirectToRoute('login');
            }
            $email = EmailNormalizer::normalize($typed);
            $limiterKey = EmailNormalizer::limiterKey($email);

            // Gedrosselt wird je Adresse UND IP (Sicherheitspruefung F24): Wer mit
            // fremder Adresse Links anfordert, erschoepft nur seinen eigenen Zaehler,
            // nicht den des Kontoinhabers. Gezaehlt werden nur Anfragen, die bis zum
            // Versand kommen (IP-Drossel, Captcha und Formular liegen davor).
            if (false === $loginEmailLimiter->create($limiterKey . '|' . ClientNetwork::of($request))->consume()->isAccepted()) {
                $this->addFlash('error', 'Zu viele Anmeldelinks für diese E-Mail. Bitte versuche es später erneut.');

                return $this->redirectToRoute('login');
            }

            // Gesucht wird mit der Schreibweise, wie sie eingetippt wurde: Gibt es
            // aeltere Konten, die sich nur in Gross- und Kleinschreibung
            // unterscheiden, landet die exakte Schreibweise in ihrem Konto.
            $user = $userRepository->findOneByLoginEmail($typed);

            if (null === $user) {
                // Ohne Konto gibt es niemanden auszusperren; hier schuetzt eine
                // Tagesgrenze je Adresse fremde Postfaecher vor Mailbomben. Die Antwort
                // bleibt dieselbe, damit sie nicht verraet, ob es ein Konto gibt.
                if (false === $loginEmailNewAddressLimiter->create($limiterKey)->consume()->isAccepted()) {
                    return $this->render('security/login_link_sent.html.twig');
                }

                // Je Netz, damit wenige Absender die gemeinsame Grenze nicht fuellen.
                if (false === $loginEmailNewAddressNetworkLimiter->create(ClientNetwork::of($request))->consume()->isAccepted()
                    || false === $loginEmailNewAddressWideNetworkLimiter->create(ClientNetwork::wide($request))->consume()->isAccepted()) {
                    return $this->render('security/login_link_sent.html.twig');
                }

                // Und eine ueber alle solchen Adressen. Konten sind davon nie betroffen.
                if (false === $loginEmailNewAddressGlobalLimiter->create('all')->consume()->isAccepted()) {
                    // error: Warnungen allein schreibt prod nicht ins Log (fingers_crossed).
                    $logger->error('Anmeldelinks an Adressen ohne Konto gedrosselt');

                    return $this->render('security/login_link_sent.html.twig');
                }

                // Gespeichert wird hier nichts, das Konto legt erst der
                // AccountCreatingLoginLinkHandler beim Einloesen des Links an.
                $user = User::forEmail($email);
            } elseif ($user->isBlocked()) {
                // Gesperrte Konten bekommen dieselbe Antwort, aber keine Mail.
                return $this->render('security/login_link_sent.html.twig');
            } elseif (false === $loginEmailAccountLimiter->create($limiterKey)->consume()->isAccepted()) {
                // Grosszuegige Tagesgrenze je Konto-Adresse ueber alle IPs: Wer viele
                // Quelladressen hat, schickt dem Konto sonst so viele Links, wie er
                // Captchas loest. Gleiche Antwort ohne Mail, damit sie nichts verraet.
                $logger->error('Anmeldelinks fuer ein Konto gedrosselt', ['user' => $user->getId()]);

                return $this->render('security/login_link_sent.html.twig');
            }

            $loginLinkDetails = $loginLinkHandler->createLoginLink($user);

            if ($data['remember_me'] ?? false) {
                $loginLinkDetails = $this->rememberLogin($loginLinkDetails);
            }

            // create a notification based on the login link details
            $notification = new CriticalMassLoginLinkNotification(
                $loginLinkDetails,
                'Dein Login auf criticalmass.in',
                senderAddress: $senderAddress
            );
            // create a recipient for this user
            $recipient = new Recipient($user->getEmail());

            // send the notification to the user
            $notifier->send($notification, $recipient);

            // render a "Login link is sent!" page
            return $this->render('security/login_link_sent.html.twig');
        }

        return $this->redirectToRoute('login');
    }

    /**
     * Der Wunsch, angemeldet zu bleiben, reist in der Query des Links mit; die
     * Bestätigungsseite (check()) gibt ihn als Formularfeld an die Firewall weiter.
     * consumeLoginLink() wertet nur user, expires und hash aus.
     */
    private function rememberLogin(LoginLinkDetails $loginLinkDetails): LoginLinkDetails
    {
        $url = $loginLinkDetails->getUrl();
        $url .= (str_contains($url, '?') ? '&' : '?').'_remember_me=1';

        return new LoginLinkDetails($url, $loginLinkDetails->getExpiresAt());
    }

    /**
     * Der Link aus der Mail landet hier (GET) und meldet noch nicht an. Linkprüfer
     * der Mailanbieter rufen ihn sonst vorab auf und verbrauchen ihn, und ein
     * untergeschobener Link würde ohne Zutun in ein fremdes Konto führen. Erst das
     * Formular (POST mit CSRF-Token) löst den Link ein; das übernimmt die Firewall
     * (login_link.check_post_only), dieser Code läuft dann nicht.
     */
    #[Route('/login_check', name: 'login_check', methods: ['GET', 'POST'], priority: 200)]
    public function check(Request $request): Response
    {
        // Alles aus dem Link reist mit, auch zusaetzlich signierte Parameter
        // (hash_parameters); nur der Remember-me-Wunsch wird eigens behandelt.
        $fields = array_filter(
            $request->query->all(),
            static fn (mixed $value, string|int $name): bool => \is_string($value) && '_remember_me' !== $name,
            \ARRAY_FILTER_USE_BOTH,
        );

        if (!isset($fields['user'], $fields['expires'], $fields['hash'])) {
            return $this->redirectToRoute('login');
        }

        // Ein abgelaufener Link fuehrt gar nicht erst auf die Bestaetigungsseite. Die
        // Signatur prueft weiter nur die Firewall beim Absenden.
        if (!ctype_digit($fields['expires']) || (int) $fields['expires'] < time()) {
            $this->addFlash('danger', 'Dieser Anmeldelink ist abgelaufen. Fordere bitte einen neuen an.');

            return $this->redirectToRoute('login');
        }

        // Wer beim Verbinden einer App zur Anmeldung geschickt wurde, landet danach
        // womoeglich ohne weitere Seite wieder bei der App.
        if ($this->continuesToAuthorization($request)) {
            $request->attributes->set(SecurityHeadersEventSubscriber::FORM_LEADS_TO_OTHER_SITE, true);
        }

        $response = $this->render('security/login_link_confirm.html.twig', [
            'fields' => $fields,
            'email' => $fields['user'],
            'remember_me' => $request->query->getBoolean('_remember_me'),
        ]);

        // Der Link steckt in Adresse und Formular: nicht zwischenspeichern.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function continuesToAuthorization(Request $request): bool
    {
        $targetPath = $this->getTargetPath($request->getSession(), 'main');

        return null !== $targetPath
            && parse_url($targetPath, \PHP_URL_PATH) === $this->generateUrl('oauth2_authorize');
    }

    /**
     * Wer /logout als Link aufruft (Lesezeichen, alte Templates), bekommt den
     * Abmeldeknopf statt einer Abmeldung. Abgemeldet wird nur per POST (logout()).
     */
    #[Route('/logout', name: 'logout_confirm', methods: ['GET'], priority: 200)]
    public function logoutConfirm(): Response
    {
        if (null === $this->getUser()) {
            return $this->redirectToRoute('login');
        }

        return $this->render('security/logout_confirm.html.twig');
    }

    /**
     * Nur POST mit CSRF-Token (security.yaml, logout.enable_csrf). Das Formular steht
     * im Benutzermenü (Template/Menu/bootstrap5.html.twig).
     */
    #[Route('/logout', name: 'logout', methods: ['POST'], priority: 200)]
    public function logout(): never
    {
        throw new \LogicException('This code should never be reached');
    }
}
