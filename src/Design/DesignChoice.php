<?php declare(strict_types=1);

namespace App\Design;

use App\Entity\User;
use Flagception\Manager\FeatureManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Neue Ansicht ja oder nein: Kontofeld vor Cookie vor Vorgabe (`DESIGN_DEFAULT`), alles nur bei aktivem Flag.
 */
class DesignChoice
{
    public const string FEATURE = 'design_v2';
    public const string COOKIE = 'cm_design';
    public const string V1 = 'v1';
    public const string V2 = 'v2';

    private ?Request $decidedFor = null;

    private bool $decision = false;

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly Security $security,
        private readonly FeatureManagerInterface $featureManager,
        #[Autowire(env: 'DESIGN_DEFAULT')]
        private readonly string $default = self::V1,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->featureManager->isActive(self::FEATURE);
    }

    public function isV2(): bool
    {
        $request = $this->requestStack->getMainRequest();

        if (null === $request) {
            return false;
        }

        if ($request !== $this->decidedFor) {
            $this->decidedFor = $request;
            $this->decision = $this->decide($request);
        }

        return $this->decision;
    }

    private function decide(Request $request): bool
    {
        if (!$this->isAvailable()) {
            return false;
        }

        $user = $this->security->getUser();

        if ($user instanceof User && null !== $user->getDesignV2()) {
            return $user->getDesignV2();
        }

        $chosen = $request->cookies->get(self::COOKIE);

        return self::V2 === (in_array($chosen, [self::V1, self::V2], true) ? $chosen : $this->default);
    }
}
