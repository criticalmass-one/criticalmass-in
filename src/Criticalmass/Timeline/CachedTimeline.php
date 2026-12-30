<?php declare(strict_types=1);

namespace App\Criticalmass\Timeline;

use App\Design\DesignChoice;
use Doctrine\Persistence\ManagerRegistry;
use Flagception\Manager\FeatureManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\ItemInterface;
use Twig\Environment;

class CachedTimeline extends Timeline
{
    private const int TTL = 300;

    public function __construct(
        ManagerRegistry $doctrine,
        Environment $twigEnvironment,
        FeatureManagerInterface $featureManager,
        private readonly DesignChoice $designChoice,
        ?LoggerInterface $logger = null,
        #[Autowire('%kernel.debug%')]
        bool $debug = true,
    ) {
        parent::__construct($doctrine, $twigEnvironment, $featureManager, $logger, $debug);
    }

    public function execute(): TimelineInterface
    {
        // Der Cache haelt fertiges HTML, je Ansicht ein eigenes.
        $cacheKey = 'criticalmass-timeline-content-' . ($this->designChoice->isV2() ? DesignChoice::V2 : DesignChoice::V1);

        if ($this->startDateTime) {
            $cacheKey .= '-start-' . $this->startDateTime->format('Y-m-d');
        }

        if ($this->endDateTime) {
            $cacheKey .= '-end-' . $this->endDateTime->format('Y-m-d');
        }

        $cache = self::cache();

        $this->contentList = $cache->get($cacheKey, function (ItemInterface $item) {
            $item->expiresAfter(self::TTL);

            $this->process();

            return $this->getTimelineContentList();
        });

        return $this;
    }

    /** Das fertige HTML nennt Namen; nach dem Loeschen eines Kontos faellt es weg. */
    public static function clearCache(): void
    {
        self::cache()->clear();
    }

    private static function cache(): FilesystemAdapter
    {
        return new FilesystemAdapter('criticalmass-timeline', self::TTL);
    }
}
