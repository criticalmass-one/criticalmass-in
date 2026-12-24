<?php declare(strict_types=1);

namespace Tests\Controller;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\Photo;

/**
 * Seitenzahlen ausserhalb des Bereichs zeigen eine gueltige Seite statt eines Fehlers.
 */
class PageNumberOutOfRangeTest extends AbstractControllerTestCase
{
    public function testListsAcceptAnyPageNumber(): void
    {
        $client = static::createClient();
        $this->loginAs($client, 'testuser@criticalmass.in');

        $photo = static::getContainer()->get('doctrine')->getRepository(Photo::class)->findOneBy(['imageName' => 'hamburg_ride_001.jpg']);
        self::assertInstanceOf(Photo::class, $photo);
        $router = static::getContainer()->get(ObjectRouterInterface::class);

        $paths = [
            '/hamburg/tracks',
            '/track/list',
            '/photos/list',
            $router->generate($photo->getRide(), 'caldera_criticalmass_photo_ride_list'),
            $router->generate($photo->getRide(), 'caldera_criticalmass_photo_manage'),
            '/boards/general',
        ];

        foreach ($paths as $path) {
            foreach (['0', '-1', '9223372036854775807'] as $page) {
                $client->request('GET', $path, ['page' => $page]);

                self::assertSame(200, $client->getResponse()->getStatusCode(), $path . '?page=' . $page);
            }
        }
    }
}
