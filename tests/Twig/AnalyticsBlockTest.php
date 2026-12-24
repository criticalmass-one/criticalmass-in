<?php declare(strict_types=1);

namespace Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Twig\Environment;

/**
 * Konto- und Aktivitaetsseiten sowie Seiten mit einem Schluessel in der Adresse
 * laden keine Reichweitenmessung: Sie leeren den Block `analytics` des Rahmens.
 */
final class AnalyticsBlockTest extends KernelTestCase
{
    /** Ganze Verzeichnisse, damit auch neue Seiten dort nicht vergessen werden. */
    private const array PRIVATE_DIRECTORIES = [
        'Activity',
        'ApiToken',
        'ConnectedApps',
        'OAuth2',
        'PlannedRoute',
        'Profile',
        'ProfileColor',
        'ProfileManagement',
        'ProfilePhoto',
        'Strava',
        'Track',
        'Upload',
    ];

    private const array PRIVATE_TEMPLATES = [
        'Forum/subscriptions.html.twig',
        'Participation/list.html.twig',
        'PhotoGallery/user_list.html.twig',
        'PhotoManagement/ride_list.html.twig',
        'PhotoManagement/user_list.html.twig',
        'security/login_link_confirm.html.twig',
    ];

    /** @return iterable<string, array{string}> */
    public static function privateTemplates(): iterable
    {
        $root = \dirname(__DIR__, 2);
        $templates = self::PRIVATE_TEMPLATES;

        $finder = (new Finder())->files()->in($root . '/templates')->path(sprintf('#^(%s)/#', implode('|', self::PRIVATE_DIRECTORIES)))->name('*.twig');

        foreach ($finder as $file) {
            if (str_contains($file->getContents(), '{% extends ')) {
                $templates[] = $file->getRelativePathname();
            }
        }

        $controllers = (new Finder())->files()->in([$root . '/src/Controller/Profile', $root . '/src/Controller/Activity'])->name('*.php');

        foreach ($controllers as $controller) {
            preg_match_all('/[\'"]([\w\/-]+\.html\.twig)[\'"]/', $controller->getContents(), $matches);

            $templates = [...$templates, ...$matches[1]];
        }

        foreach (array_unique($templates) as $template) {
            yield $template => [$template];
        }
    }

    #[DataProvider('privateTemplates')]
    public function testPrivatePagesDoNotLoadAnalytics(string $template): void
    {
        self::assertSame('', trim($this->renderAnalytics($template)));
    }

    public function testPublicPagesLoadAnalytics(): void
    {
        self::assertStringContainsString('js/matomo-init.js?v=', $this->renderAnalytics('City/show.html.twig'));
    }

    public function testInitScriptReducesTheReportedData(): void
    {
        $script = (string) file_get_contents(\dirname(__DIR__, 2) . '/public/js/matomo-init.js');
        $pageView = strpos($script, "'trackPageView'");

        self::assertIsInt($pageView);

        foreach (['disableCookies', 'disableBrowserFeatureDetection', 'setCustomUrl', 'setReferrerUrl', 'setCustomRequestProcessing'] as $command) {
            $position = strpos($script, sprintf("'%s'", $command));

            self::assertIsInt($position, $command);
            self::assertLessThan($pageView, $position, sprintf('%s muss vor trackPageView stehen.', $command));
        }
    }

    private function renderAnalytics(string $template): string
    {
        return self::getContainer()->get(Environment::class)->load($template)->renderBlock('analytics');
    }
}
