<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Controller\Api\BaseController;
use App\Security\ApiToken\ApiAccess;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Jeder lesende API-Endpunkt muss sagen, ob er frei ist oder welches Recht er verlangt.
 */
final class ApiAccessDeclarationTest extends KernelTestCase
{
    public function testEveryReadingEndpointDeclaresItsAccess(): void
    {
        $checked = 0;

        foreach (static::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            $controller = $route->getDefault('_controller');
            [$class, $method] = (\is_array($controller) ? $controller : explode('::', (string) $controller)) + [1 => '__invoke'];

            if (!is_subclass_of($class, BaseController::class) || ([] !== $route->getMethods() && !\in_array('GET', $route->getMethods(), true))) {
                continue;
            }

            self::assertCount(1, (new \ReflectionMethod($class, $method))->getAttributes(ApiAccess::class), sprintf('#[ApiAccess] fehlt: %s', $name));
            ++$checked;
        }

        self::assertGreaterThanOrEqual(23, $checked);
    }
}
