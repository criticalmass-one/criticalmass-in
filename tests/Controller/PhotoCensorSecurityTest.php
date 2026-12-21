<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Image\PhotoManipulator\PhotoManipulatorInterface;
use App\Entity\Photo;
use App\Criticalmass\Image\PhotoManipulator\PhotoInterface\ManipulateablePhotoInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * F31: POST /photo/{id}/censor lief ohne CSRF-Token und mit beliebig vielen Bereichen.
 */
class PhotoCensorSecurityTest extends AbstractControllerTestCase
{
    private const string OWNER = 'testuser@criticalmass.in';
    private const string PHOTO = 'hamburg_ride_001.jpg';

    /** @var list<int> Zahl der Bereiche je censor()-Aufruf */
    public static array $censorCalls = [];

    /** @var list<int> Winkel je rotate()-Aufruf */
    public static array $rotateCalls = [];

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        self::$censorCalls = [];
        self::$rotateCalls = [];

        // Ohne Imagick und ohne echte Dateien: Der Test prueft nur, was den Manipulator erreicht.
        static::getContainer()->set(PhotoManipulatorInterface::class, new class implements PhotoManipulatorInterface {
            public function open(ManipulateablePhotoInterface $photo): PhotoManipulatorInterface
            {
                return $this;
            }

            public function save(): string
            {
                return 'censored.jpg';
            }

            public function rotate(int $angle): PhotoManipulatorInterface
            {
                PhotoCensorSecurityTest::$rotateCalls[] = $angle;

                return $this;
            }

            /** @param array<mixed> $areaDataList */
            public function censor(array $areaDataList, int $displayWidth): PhotoManipulatorInterface
            {
                PhotoCensorSecurityTest::$censorCalls[] = \count($areaDataList);

                return $this;
            }
        });

        $this->loginAs($client, self::OWNER);

        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.photo_censor');
        $factory->create('user-' . $this->getUser(self::OWNER)->getId())->reset();

        /** @var RateLimiterFactoryInterface $rotate */
        $rotate = static::getContainer()->get('limiter.photo_rotate');
        $rotate->create('user-' . $this->getUser(self::OWNER)->getId())->reset();

        return $client;
    }

    private function photo(): Photo
    {
        $photo = static::getContainer()->get('doctrine')->getRepository(Photo::class)->findOneBy(['imageName' => self::PHOTO]);
        self::assertInstanceOf(Photo::class, $photo);

        return $photo;
    }

    private function token(KernelBrowser $client, Photo $photo): string
    {
        $crawler = $client->request('GET', sprintf('/photo/%d/censor', $photo->getId()));
        self::assertResponseIsSuccessful();

        return (string) $crawler->filter('#save')->attr('data-csrf-token');
    }

    /** @param list<mixed> $areas */
    private function post(KernelBrowser $client, Photo $photo, array $areas, ?string $token): void
    {
        $server = ['CONTENT_TYPE' => 'text/plain'];

        if (null !== $token) {
            $server['HTTP_X_CSRF_TOKEN'] = $token;
        }

        $client->request('POST', sprintf('/photo/%d/censor?width=800', $photo->getId()), [], [], $server, json_encode($areas));
    }

    public function testCensorWithoutTokenIsRejected(): void
    {
        $client = $this->client();
        $photo = $this->photo();

        $this->post($client, $photo, [['x' => 1, 'y' => 1, 'width' => 10, 'height' => 10]], null);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], self::$censorCalls);
    }

    public function testCensorWithTokenWorks(): void
    {
        $client = $this->client();
        $photo = $this->photo();

        $this->post($client, $photo, [['x' => 1, 'y' => 1, 'width' => 10, 'height' => 10]], $this->token($client, $photo));

        self::assertResponseIsSuccessful();
        self::assertSame([1], self::$censorCalls);
    }

    public function testTooManyAreasAreRejected(): void
    {
        $client = $this->client();
        $photo = $this->photo();

        $areas = array_fill(0, 10000, ['x' => 1, 'y' => 1, 'width' => 10, 'height' => 10]);
        $this->post($client, $photo, $areas, $this->token($client, $photo));

        self::assertResponseStatusCodeSame(400);
        self::assertSame([], self::$censorCalls);
    }

    public function testMalformedAreasAreRejectedWithoutServerError(): void
    {
        $client = $this->client();
        $photo = $this->photo();
        $token = $this->token($client, $photo);

        foreach ([[5], [['x' => 'a']], [['x' => -5, 'y' => 1, 'width' => 10, 'height' => 10]]] as $areas) {
            $this->post($client, $photo, $areas, $token);
            self::assertResponseStatusCodeSame(400);
        }

        self::assertSame([], self::$censorCalls);
    }

    public function testCensorIsRateLimited(): void
    {
        $client = $this->client();
        $photo = $this->photo();
        $token = $this->token($client, $photo);

        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.photo_censor');
        $limiter = $factory->create('user-' . $this->getUser(self::OWNER)->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        $this->post($client, $photo, [['x' => 1, 'y' => 1, 'width' => 10, 'height' => 10]], $token);

        self::assertResponseStatusCodeSame(429);
        self::assertSame([], self::$censorCalls);
        $limiter->reset();
    }

    /**
     * Ein gueltiges Token aus der Sitzung des Clients, wie es die Fotoverwaltung ausgibt.
     */
    private function csrfToken(KernelBrowser $client, string $id): string
    {
        $container = static::getContainer();
        $cookie = $client->getCookieJar()->get('MOCKSESSID');
        self::assertNotNull($cookie);

        $session = $container->get('session.factory')->createSession();
        $session->setId($cookie->getValue());
        $session->start();

        $request = new Request();
        $request->setSession($session);
        $container->get('request_stack')->push($request);

        try {
            return $container->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $session->save();
            $container->get('request_stack')->pop();
        }
    }

    /**
     * Drehen fuehrt denselben teuren Pfad aus wie Zensieren und war ungedrosselt.
     */
    public function testRotateIsRateLimited(): void
    {
        $client = $this->client();
        $photo = $this->photo();
        // Eine Seite aufrufen, damit die Sitzung (und ihr Cookie) besteht.
        $this->token($client, $photo);
        $token = $this->csrfToken($client, 'photo_rotate_' . $photo->getId());

        $client->request('POST', sprintf('/photo/%d/rotate', $photo->getId()), ['_token' => $token, 'direction' => 'left']);
        self::assertResponseRedirects();
        self::assertSame([-90], self::$rotateCalls);

        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.photo_rotate');
        $limiter = $factory->create('user-' . $this->getUser(self::OWNER)->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        $client->request('POST', sprintf('/photo/%d/rotate', $photo->getId()), ['_token' => $token]);

        self::assertResponseStatusCodeSame(429);
        self::assertSame([-90], self::$rotateCalls);
        $limiter->reset();
    }
}
