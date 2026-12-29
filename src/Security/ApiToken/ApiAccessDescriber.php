<?php declare(strict_types=1);

namespace App\Security\ApiToken;

use Nelmio\ApiDocBundle\OpenApiPhp\Util;
use Nelmio\ApiDocBundle\RouteDescriber\RouteDescriberInterface;
use Nelmio\ApiDocBundle\RouteDescriber\RouteDescriberTrait;
use OpenApi\Annotations as OA;
use OpenApi\Generator;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Routing\Route;

/**
 * Schreibt in die API-Beschreibung, was #[ApiAccess] verlangt: Recht, moegliche
 * Tokens und die Antworten 401 und 403.
 */
// Nach dem PhpDocDescriber (-275), der sonst keine Beschreibung mehr eintraegt.
#[AutoconfigureTag('nelmio_api_doc.route_describer', ['priority' => -280])]
final class ApiAccessDescriber implements RouteDescriberInterface
{
    use RouteDescriberTrait;

    /** Als Parameter geht das Token nur beim Lesen. */
    private const array READ_SECURITY = [['ApiToken' => []], ['ApiTokenQuery' => []], ['ServiceToken' => []]];

    public function describe(OA\OpenApi $api, Route $route, \ReflectionMethod $reflectionMethod): void
    {
        $access = ($reflectionMethod->getAttributes(ApiAccess::class)[0] ?? null)?->newInstance();

        if (null === $access) {
            return;
        }

        foreach ($this->getOperations($api, $route) as $operation) {
            $note = $access->serviceOnly || null === $access->scope
                ? 'Internal services only.'
                : sprintf('Required scope: <code>%s</code>.', $access->scope->value);

            $operation->description = Generator::isDefault($operation->description) ? $note : $operation->description . "\n\n" . $note;

            if ($access->serviceOnly) {
                $operation->security = [['ServiceToken' => []]];
            } elseif (PublicRideQuery::PATH === $route->getPath() && 'get' === $operation->method) {
                $operation->security = [new \stdClass(), ...self::READ_SECURITY];
            } elseif ('get' === $operation->method) {
                $operation->security = self::READ_SECURITY;
            }

            $this->addResponse($operation, 401, 'Returned when the token is missing or invalid');
            $this->addResponse($operation, 403, 'Returned when the token does not allow this request');
        }
    }

    private function addResponse(OA\Operation $operation, int $status, string $description): void
    {
        $response = Util::getIndexedCollectionItem($operation, OA\Response::class, $status);

        if (Generator::isDefault($response->description)) {
            $response->description = $description;
        }
    }
}
