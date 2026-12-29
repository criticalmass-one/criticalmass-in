<?php declare(strict_types=1);

namespace Tests\Controller\Ride;

use App\Criticalmass\Router\ObjectRouterInterface;
use App\Entity\Track;
use Tests\Controller\AbstractControllerTestCase;

class TracksTabTest extends AbstractControllerTestCase
{
    /**
     * Die Haekchen zum Ein- und Ausblenden gehoerten zur alten Zeitrafferkarte,
     * kein Skript wertet sie noch aus. Die Farbe des Tracks auf der Karte bleibt.
     */
    public function testTheTrackListHasColoursButNoControlsWithoutFunction(): void
    {
        $client = static::createClient();
        $track = static::getContainer()->get('doctrine')->getRepository(Track::class)
            ->findOneBy(['enabled' => true, 'deleted' => false], ['id' => 'ASC']);
        $this->assertNotNull($track);
        $this->assertNotNull($track->getRide());

        $crawler = $client->request('GET', static::getContainer()->get(ObjectRouterInterface::class)->generate($track->getRide()));

        $this->assertResponseIsSuccessful();

        $rows = $crawler->filter('#tracks table tbody tr');
        $this->assertGreaterThan(0, $rows->count());
        $this->assertCount(0, $crawler->filter('#tracks input'));
        $this->assertCount($rows->count(), $crawler->filter('#tracks tbody td[style*="background-color: rgba("]'));
        $this->assertSame($crawler->filter('#tracks thead th')->count(), $rows->first()->filter('td')->count());
    }
}
