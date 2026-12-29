<?php declare(strict_types=1);

namespace Tests\Enum;

use App\Enum\ActivitySport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ActivitySportTest extends TestCase
{
    /**
     * Die Bezeichnungen, wie sie im Kontoexport eines deutschen Strava-Kontos stehen (12/2026).
     */
    #[DataProvider('germanStravaLabels')]
    public function testGermanStravaExportLabels(string $label, ActivitySport $expected): void
    {
        self::assertSame($expected, ActivitySport::fromLabel($label));
    }

    /**
     * @return iterable<string, array{string, ActivitySport}>
     */
    public static function germanStravaLabels(): iterable
    {
        $labels = [
            'Radfahrt' => ActivitySport::RIDE,
            'E-Bike-Radfahrt' => ActivitySport::EBIKE_RIDE,
            'Virtuelle Radfahrt' => ActivitySport::VIRTUAL_RIDE,
            'Spaziergang' => ActivitySport::WALK,
            'Wandern' => ActivitySport::HIKE,
            'Lauf' => ActivitySport::RUN,
            'Schwimmen' => ActivitySport::SWIM,
            'Kanu' => ActivitySport::WATER,
            'Stand-up-Paddeln' => ActivitySport::WATER,
            'Segeln' => ActivitySport::WATER,
            'Ski Alpin' => ActivitySport::WINTER,
            'Snowboarden' => ActivitySport::WINTER,
            'Yoga' => ActivitySport::OTHER,
            'Inlineskaten' => ActivitySport::OTHER,
        ];

        foreach ($labels as $label => $sport) {
            yield $label => [$label, $sport];
        }
    }
}
