<?php declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #1395: In den Upload-Verzeichnissen führt Apache nichts aus. Geprüft wird das Muster aus
 * public/.htaccess selbst; Apache wertet es wie PHP mit PCRE aus.
 */
class UploadDirectoryRulesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addresses(): iterable
    {
        yield 'script' => ['/cities/65a1.php', true];
        yield 'upper case' => ['/rides/65a1.PHP8', true];
        yield 'script extension before the last one' => ['/cities/65a1.php.jpg', true];
        yield 'path behind the script' => ['/cities/65a1.php/photo.jpg', true];
        yield 'less common handler' => ['/teaser/65a1.pht', true];
        yield 'below the Liip cache' => ['/media/cache/city_image_wide/65a1.php', true];
        yield 'dropped .htaccess' => ['/users/.htaccess', true];

        yield 'image' => ['/cities/65a1.jpg', false];
        yield 'rendition' => ['/media/cache/city_image_wide/65a1.jpeg', false];
        yield 'rendition still to be computed' => ['/media/cache/resolve/city_image_wide/65a1.webp', false];
        yield 'name containing php' => ['/cities/php_65a1.jpg', false];
        yield 'route' => ['/photos/list', false];
        yield 'front controller' => ['/index.php', false];
    }

    public function testOriginalsAreNotServedFromAnyUploadDirectory(): void
    {
        $rules = (string) file_get_contents(__DIR__ . '/../../public/.htaccess');

        self::assertSame(1, preg_match('/RewriteCond %\{REQUEST_FILENAME\} -f\s+RewriteRule (\S+) - \[R=404,L\]/', $rules, $matches));

        foreach (['tracks', 'photos', 'users', 'cities', 'rides', 'teaser'] as $directory) {
            self::assertSame(1, preg_match('#' . $matches[1] . '#', $directory . '/65a1.jpg'), $directory);
        }

        foreach (['media/cache/city_image_wide/65a1.jpg', 'build/app.js', 'images/rides/logo.png'] as $served) {
            self::assertSame(0, preg_match('#' . $matches[1] . '#', $served), $served);
        }
    }

    #[DataProvider('addresses')]
    public function testScriptsAreDeniedAndImagesAreNot(string $address, bool $denied): void
    {
        $rules = (string) file_get_contents(__DIR__ . '/../../public/.htaccess');

        self::assertSame(1, preg_match('/<If "%\{REQUEST_URI\} =~ m(#[^"]+#)">\s+Require all denied/', $rules, $matches));
        self::assertSame($denied, 1 === preg_match($matches[1], $address));
    }
}
