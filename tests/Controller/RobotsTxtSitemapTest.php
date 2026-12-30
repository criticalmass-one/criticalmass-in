<?php declare(strict_types=1);

namespace Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * robots.txt, die Route und die Vorgabe der Basisadresse muessen dieselbe
 * Adresse nennen. In Produktion gilt die Vorgabe aus der Konfiguration.
 */
final class RobotsTxtSitemapTest extends KernelTestCase
{
    public function testRobotsTxtNamesTheSitemap(): void
    {
        self::bootKernel();

        $config = Yaml::parseFile(\dirname(__DIR__, 2) . '/config/packages/presta_sitemap.yaml');
        $baseUrl = $config['parameters']['env(SITEMAP_BASE_URL)'];
        $path = static::getContainer()->get('router')->generate('PrestaSitemapBundle_index', ['_format' => 'xml']);

        self::assertSame('https://criticalmass.in', $baseUrl);
        self::assertSame('/sitemap.xml', $path);

        $robots = (string) file_get_contents(\dirname(__DIR__, 2) . '/public/robots.txt');
        preg_match_all('/^Sitemap: (.*)$/m', $robots, $matches);

        self::assertSame([$baseUrl . $path], $matches[1]);
    }
}
