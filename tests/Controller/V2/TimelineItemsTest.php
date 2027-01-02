<?php declare(strict_types=1);

namespace Tests\Controller\V2;

use App\Criticalmass\SocialNetwork\FeedsApi\Dto\FeedItem;
use App\Criticalmass\StaticMap\StaticMapUrlGenerator;
use App\Criticalmass\Timeline\Item\PhotoCommentItem;
use App\Criticalmass\Timeline\Item\RidePhotoItem;
use App\Criticalmass\Timeline\Item\RideTrackItem;
use App\Criticalmass\Timeline\Item\SocialNetworkFeedItemItem;
use App\Entity\FrontpageTeaser;
use App\Entity\FrontpageTeaserButton;
use App\Entity\Photo;
use App\Entity\Post;
use App\Entity\Track;
use PHPUnit\Framework\Attributes\TestWith;

final class TimelineItemsTest extends AbstractV2TestCase
{
    /** @param array<string, mixed> $context */
    private function render(string $template, array $context): string
    {
        return static::getContainer()->get('twig')->render($template, $context);
    }

    private function feedItem(string $permalink): SocialNetworkFeedItemItem
    {
        $now = new \DateTimeImmutable('-1 hour');

        return (new SocialNetworkFeedItemItem())->setFeedItem(new FeedItem(
            id: 1, uniqueIdentifier: 'xss', permalink: $permalink, title: 'Beitragstitel', text: 'Beitragstext',
            dateTime: $now, hidden: false, deleted: false, createdAt: $now, profileId: 1,
        ));
    }

    public function testFeedItemLinksOnlySafeAddresses(): void
    {
        $html = $this->render('v2/Timeline/Items/socialNetworkFeed.html.twig', ['item' => $this->feedItem('javascript:alert(1)')]);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringContainsString('Beitragstitel', $html);

        $html = $this->render('v2/Timeline/Items/socialNetworkFeed.html.twig', ['item' => $this->feedItem('https://example.org/beitrag')]);
        self::assertMatchesRegularExpression('#href="https://example\.org/beitrag"[^>]*rel="[^"]*nofollow#', $html);
    }

    /** TrackMapImageListener loescht das Bild eines zurueckgezogenen Tracks nur unter der Farbe des Nutzers. */
    public function testTrackMapIsOrderedInTheColourUnderWhichItIsDeleted(): void
    {
        $track = $this->em()->getRepository(Track::class)->findOneBy([]);
        self::assertInstanceOf(Track::class, $track);
        $color = $track->getUser()->getColor();

        $generator = $this->createMock(StaticMapUrlGenerator::class);
        $generator->expects(self::once())->method('forPolyline')->with('abc', $color)->willReturn('https://maps.jetzt/bild.webp');
        static::getContainer()->set(StaticMapUrlGenerator::class, $generator);

        $item = (new RideTrackItem())
            ->setTrack($track)->setRide($track->getRide())->setRideTitle('Tour')->setRideEnabled(true)
            ->setDistance(12.5)->setDuration(3600)->setPolyline('abc')->setPolylineColor('#000000');
        $item->setUser($track->getUser())->setDateTime(new \DateTime());

        $html = $this->render('v2/Timeline/Items/rideTrack.html.twig', ['item' => $item]);

        self::assertStringContainsString('src="https://maps.jetzt/bild.webp"', $html);
        self::assertStringNotContainsString('data-controller="map', $html);
    }

    public function testPhotosGoThroughThePhotoImageFunction(): void
    {
        $photo = $this->em()->getRepository(Photo::class)->findOneBy(['enabled' => true, 'deleted' => false], ['id' => 'ASC']);
        self::assertInstanceOf(Photo::class, $photo);
        // Mit Profilbild steht der Avatar vor dem Foto.
        $photo->getUser()->setImageName('avatar.jpg');

        $item = (new RidePhotoItem())->setRide($photo->getRide())->setCounter(1)->setRideEnabled(true)->addPreviewPhoto($photo);
        $item->setUser($photo->getUser())->setDateTime(new \DateTime());
        $html = $this->render('v2/Timeline/Items/ridePhoto.html.twig', ['item' => $item]);
        $twig = static::getContainer()->get('twig');

        self::assertGreaterThan(0, preg_match_all('/<img[^>]+src="([^"]+)"/', $html, $matches));

        $urls = array_map(
            static fn (string $filter): string => $twig->createTemplate("{{ photo_image_url(photo, '$filter') }}")->render(['photo' => $photo]),
            ['gallery_photo_thumb', 'gallery_photo_standard'],
        );
        self::assertNotEmpty(array_intersect($matches[1], $urls));
    }

    /** Das Bild ist der ganze Verweis, ohne Text dafuer hat er keinen Namen. */
    #[TestWith(['v2/Timeline/Items/photoComment.html.twig'])]
    #[TestWith(['Timeline/Items/photoComment.html.twig'])]
    public function testCommentedPhotosHaveAName(string $template): void
    {
        $photo = $this->em()->getRepository(Photo::class)->findOneBy(['enabled' => true, 'deleted' => false]);
        self::assertInstanceOf(Photo::class, $photo);
        $post = (new Post())->setPhoto($photo)->setUser($photo->getUser())->setText('Schön!')->setDateTime(new \DateTime());
        $this->em()->persist($post);
        $this->em()->flush();

        $item = (new PhotoCommentItem())->setRide($photo->getRide())->addPost($post);
        $item->setUser($photo->getUser())->setDateTime(new \DateTime());

        self::assertStringContainsString('alt="Foto von ' . $photo->getUser()->getUsername() . '"', $this->render($template, ['item' => $item]));
    }

    public function testForumPreviewDoesNotEscapeTheTextTwice(): void
    {
        $html = $this->render('v2/Timeline/_includes/preview.html.twig', ['text' => 'Licht & "Technik" **fett** 1 < 2 &lt;script&gt;alert(1)&lt;/script&gt;']);
        $text = html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5);

        self::assertStringContainsString('Licht & "Technik" fett 1 < 2 <script>', $text);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('&amp;amp;', $html);
    }

    public function testTeaserButtonsLinkOnlySafeAddresses(): void
    {
        $teaser = (new FrontpageTeaser())->setHeadline('Teaserprobe')->setText('Text')->setPosition(1)
            ->setCreatedAt(new \DateTime())->setValidFrom(new \DateTime('-1 day'))->setValidUntil(new \DateTime('+1 day'));

        foreach (['Innen' => '/citylist', 'Böse' => 'javascript:alert(1)', 'Aussen' => 'https://example.org/'] as $caption => $link) {
            $teaser->addButton((new FrontpageTeaserButton())->setCaption($caption)->setLink($link)->setPosition(1)
                ->setCreatedAt(new \DateTime())->setFrontpageTeaser($teaser));
        }

        $this->em()->persist($teaser);

        foreach ($teaser->getButtons() as $button) {
            $this->em()->persist($button);
        }

        $this->em()->flush();
        $this->em()->clear();

        $crawler = $this->client->request('GET', '/');
        $this->assertNewDesign();

        self::assertStringContainsString('Teaserprobe', $crawler->filter('main')->text());
        self::assertCount(1, $crawler->filter('main a.cm-btn[href="/citylist"]'));
        self::assertCount(1, $crawler->filter('main a.cm-btn[href="https://example.org/"]'));
        self::assertCount(0, $crawler->filter('a[href^="javascript"]'));
    }
}
