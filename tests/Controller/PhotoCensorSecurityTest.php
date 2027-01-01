<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Image\PhotoManipulator\PhotoManipulatorInterface;
use App\Criticalmass\Image\PhotoManipulator\Storage\PhotoStorageInterface;
use App\Entity\Photo;
use App\Form\Type\PhotoCensorType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Tests\Controller\Photo\Double\FakePhotoStorage;
use Tests\Controller\Photo\Double\RecordingPhotoManipulator;

/**
 * F31: POST /photo/{id}/censor lief ohne CSRF-Token und mit beliebig vielen Bereichen.
 *
 * Die Seite ist inzwischen ein Formular (PhotoCensorType); die Schranken von
 * damals gelten unveraendert. Mehr Faelle in PhotoCensorControllerTest.
 */
class PhotoCensorSecurityTest extends AbstractControllerTestCase
{
    private const string OWNER = 'testuser@criticalmass.in';
    private const string PHOTO = 'hamburg_ride_001.jpg';

    private RecordingPhotoManipulator $manipulator;

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();

        // Ohne Bildtreiber und ohne echte Dateien: Der Test prueft nur, was den Manipulator erreicht.
        $this->manipulator = new RecordingPhotoManipulator();
        static::getContainer()->set(PhotoManipulatorInterface::class, $this->manipulator);
        static::getContainer()->set(PhotoStorageInterface::class, new FakePhotoStorage());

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

        return (string) $crawler->filter('input[name="photo_censor[_token]"]')->attr('value');
    }

    /**
     * Das Formular der Seite: Flaechen als JSON in einem versteckten Feld, das Token als Formularfeld.
     *
     * @param list<mixed> $areas
     */
    private function post(KernelBrowser $client, Photo $photo, array $areas, ?string $token): void
    {
        $fields = ['areas' => json_encode($areas), 'width' => '800', 'height' => '600', 'image' => PhotoCensorType::imageKey($photo)];

        if (null !== $token) {
            $fields['_token'] = $token;
        }

        $client->request('POST', sprintf('/photo/%d/censor', $photo->getId()), ['photo_censor' => $fields]);
    }

    /** @return list<int> Zahl der Bereiche je censor()-Aufruf */
    private function censorCalls(): array
    {
        return array_map(static fn (array $call): int => \count($call['areas']), $this->manipulator->censorCalls);
    }

    public function testCensorWithoutTokenIsRejected(): void
    {
        $client = $this->client();
        $photo = $this->photo();

        $this->post($client, $photo, [['x' => 1, 'y' => 1, 'width' => 10, 'height' => 10]], null);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->censorCalls());
    }

    public function testCensorWithTokenWorks(): void
    {
        $client = $this->client();
        $photo = $this->photo();

        $this->post($client, $photo, [['x' => 1, 'y' => 1, 'width' => 10, 'height' => 10]], $this->token($client, $photo));

        self::assertResponseRedirects();
        self::assertSame([1], $this->censorCalls());
    }

    public function testTooManyAreasAreRejected(): void
    {
        $client = $this->client();
        $photo = $this->photo();

        $areas = array_fill(0, 10000, ['x' => 1, 'y' => 1, 'width' => 10, 'height' => 10]);
        $this->post($client, $photo, $areas, $this->token($client, $photo));

        // Eine abgelehnte Eingabe ist ein Formularfehler (422), kein Serverfehler.
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->censorCalls());
    }

    public function testMalformedAreasAreRejectedWithoutServerError(): void
    {
        $client = $this->client();
        $photo = $this->photo();
        $token = $this->token($client, $photo);

        foreach ([[5], [['x' => 'a']], [['x' => -5, 'y' => 1, 'width' => 10, 'height' => 10]]] as $areas) {
            $this->post($client, $photo, $areas, $token);
            self::assertResponseStatusCodeSame(422);
        }

        self::assertSame([], $this->censorCalls());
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
        self::assertSame([], $this->censorCalls());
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
        self::assertSame([-90], $this->manipulator->rotateCalls);

        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.photo_rotate');
        $limiter = $factory->create('user-' . $this->getUser(self::OWNER)->getId());

        while ($limiter->consume()->isAccepted()) {
        }

        $client->request('POST', sprintf('/photo/%d/rotate', $photo->getId()), ['_token' => $token]);

        self::assertResponseStatusCodeSame(429);
        self::assertSame([-90], $this->manipulator->rotateCalls);
        $limiter->reset();
    }

    /** Wie beim Zensieren: Ein geloeschtes Foto bearbeitet nur noch die Administration. */
    public function testTheOwnerCannotRotateADeletedPhoto(): void
    {
        $client = $this->client();
        $photo = $this->photo();
        $this->token($client, $photo);
        $token = $this->csrfToken($client, 'photo_rotate_' . $photo->getId());
        $connection = static::getContainer()->get('doctrine')->getConnection();
        $connection->executeStatement('UPDATE photo SET deleted = true WHERE id = ?', [$photo->getId()]);
        static::getContainer()->get('doctrine')->getManager()->clear();

        try {
            $client->request('POST', sprintf('/photo/%d/rotate', $photo->getId()), ['_token' => $token]);

            self::assertResponseStatusCodeSame(404);
            self::assertSame([], $this->manipulator->rotateCalls);
        } finally {
            $connection->executeStatement('UPDATE photo SET deleted = false WHERE id = ?', [$photo->getId()]);
        }
    }
}
