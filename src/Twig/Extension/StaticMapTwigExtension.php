<?php declare(strict_types=1);

namespace App\Twig\Extension;

use App\Criticalmass\StaticMap\StaticMapUrlGenerator;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class StaticMapTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly StaticMapUrlGenerator $staticMapUrlGenerator,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('static_map_polyline', $this->staticMapUrlGenerator->forPolyline(...)),
            new TwigFunction('static_map_marker', $this->staticMapUrlGenerator->forMarker(...)),
        ];
    }
}
