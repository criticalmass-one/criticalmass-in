<?php declare(strict_types=1);

namespace Tests\Controller;

class ForumProfileControllerTest extends AbstractControllerTestCase
{
    public function testTheForumProfileStaysOutOfSearchEngines(): void
    {
        $client = static::createClient();
        $client->request('GET', '/forum/user/testuser');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
    }

    /** Eine Sperre hier verhinderte, dass Suchmaschinen das noindex der Seiten lesen. */
    public function testRobotsTxtDoesNotBlockTheUserPages(): void
    {
        $robots = (string) file_get_contents(dirname(__DIR__, 2) . '/public/robots.txt');
        preg_match_all('/^Disallow: (.*)$/m', $robots, $matches);

        self::assertSame(['/api/', '/profile/', '/login_check'], $matches[1]);
    }
}
