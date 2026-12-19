<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Controller\Api\BaseController;
use App\Security\ApiToken\ApiAccess;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Jeder API-Endpunkt muss sagen, ob er frei ist oder welches Recht er verlangt.
 */
final class ApiAccessDeclarationTest extends KernelTestCase
{
    public function testEveryEndpointDeclaresItsAccess(): void
    {
        $checked = 0;

        foreach (static::getContainer()->get('router')->getRouteCollection() as $name => $route) {
            $controller = $route->getDefault('_controller');
            [$class, $method] = (\is_array($controller) ? $controller : explode('::', (string) $controller)) + [1 => '__invoke'];

            if (!is_subclass_of($class, BaseController::class)) {
                continue;
            }

            $attributes = (new \ReflectionMethod($class, $method))->getAttributes(ApiAccess::class);
            self::assertCount(1, $attributes, sprintf('#[ApiAccess] fehlt: %s', $name));

            if ([] !== $route->getMethods() && !\in_array('GET', $route->getMethods(), true)) {
                $access = $attributes[0]->newInstance();
                self::assertTrue(
                    $access->serviceOnly || str_ends_with((string) $access->scope?->value, ':write'),
                    sprintf('%s schreibt, verlangt aber kein Schreibrecht', $name),
                );
            }

            ++$checked;
        }

        self::assertGreaterThanOrEqual(50, $checked);
    }
}
