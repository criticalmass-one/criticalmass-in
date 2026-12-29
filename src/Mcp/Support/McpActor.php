<?php declare(strict_types=1);

namespace App\Mcp\Support;

use App\Entity\User;
use League\Bundle\OAuth2ServerBundle\Security\Authentication\Token\OAuth2Token;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * In wessen Namen und über welche App ein MCP-Aufruf läuft.
 */
class McpActor
{
    public function __construct(
        private readonly Security $security,
    ) {
    }

    public function user(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }

    public function clientId(): ?string
    {
        $token = $this->security->getToken();

        return $token instanceof OAuth2Token ? $token->getOAuthClientId() : null;
    }
}
