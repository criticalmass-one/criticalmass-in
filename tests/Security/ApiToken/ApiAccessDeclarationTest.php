<?php declare(strict_types=1);

namespace Tests\Security\ApiToken;

use App\Controller\Api\BaseController;
use App\Security\ApiToken\ApiAccess;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Jeder API-Endpunkt muss sagen, welches Recht er verlangt oder dass er nur Diensten offensteht.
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

            $access = $attributes[0]->newInstance();
            self::assertTrue($access->serviceOnly || null !== $access->scope, sprintf('%s nennt weder ein Recht noch serviceOnly', $name));

            if ([] !== $route->getMethods() && !\in_array('GET', $route->getMethods(), true)) {
                self::assertTrue(
                    $access->serviceOnly || str_ends_with($access->scope->value, ':write'),
                    sprintf('%s schreibt, verlangt aber kein Schreibrecht', $name),
                );
            } elseif (null !== $access->scope) {
                self::assertStringEndsWith(':read', $access->scope->value, sprintf('%s liest, verlangt aber kein Leserecht', $name));
            }

            ++$checked;
        }

        self::assertGreaterThanOrEqual(50, $checked);
    }
}
