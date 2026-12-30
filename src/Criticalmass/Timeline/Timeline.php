<?php declare(strict_types=1);

namespace App\Criticalmass\Timeline;

use App\Criticalmass\Timeline\Collector\RidePhotoCollector;
use App\Criticalmass\Timeline\Collector\SocialNetworkFeedItemCollector;
use App\Criticalmass\Timeline\Collector\TimelineCollectorInterface;
use App\Criticalmass\Timeline\Item\ItemInterface;
use Doctrine\Persistence\ManagerRegistry;
use Flagception\Manager\FeatureManagerInterface;
use Psr\Log\LoggerInterface;
use Twig\Environment;

class Timeline implements TimelineInterface
{
    protected array $collectorList = [];

    protected array $items = [];

    protected array $contentList = [];

    protected ?\DateTime $startDateTime = null;

    protected ?\DateTime $endDateTime = null;

    public function __construct(
        protected readonly ManagerRegistry $doctrine,
        protected readonly Environment $twigEnvironment,
        protected readonly FeatureManagerInterface $featureManager,
        protected readonly ?LoggerInterface $logger = null,
        protected readonly bool $debug = true,
    ) {
    }

    public function addCollector(TimelineCollectorInterface $collector): TimelineInterface
    {
        if ($this->checkFeatureStatusForCollector($collector)) {
            array_push($this->collectorList, $collector);
        }

        return $this;
    }

    public function setDateRange(\DateTime $startDateTime, \DateTime $endDateTime): TimelineInterface
    {
        $this->startDateTime = $startDateTime;
        $this->endDateTime = $endDateTime;

        return $this;
    }

    public function execute(): TimelineInterface
    {
        $this->process();

        return $this;
    }

    protected function process(): Timeline
    {
        $archiveOnly = $this->isArchiveRange();

        /** @var TimelineCollectorInterface $collector */
        foreach ($this->collectorList as $collector) {
            if ($archiveOnly && !$this->collectorMayReachRecentItems($collector)) {
                continue;
            }

            $collector->setDateRange($this->startDateTime, $this->endDateTime);

            $this->tolerate(function () use ($collector): void {
                $collector->execute();

                $this->items = array_merge($this->items, $collector->getItems());
            }, $collector::class);
        }

        krsort($this->items);

        $this->paginate();

        $this->createContent();

        return $this;
    }

    /**
     * paginate() verwirft alles, was aelter als drei Monate ist. Endet der Zeitraum
     * davor, bleibt von den meisten Sammlern nichts uebrig, ihre Abfragen sparen wir.
     * Ein Tag Puffer, weil die Filter ein DateTime ohne Zeitzone gegen UTC-Spalten
     * vergleichen und Eintraege so einige Stunden hinter endDateTime liegen koennen.
     */
    protected function isArchiveRange(): bool
    {
        if (null === $this->endDateTime) {
            return false;
        }

        $archiveCutoff = (new \DateTime())
            ->sub(new \DateInterval('P3M'))
            ->sub(new \DateInterval('P1D'));

        return $this->endDateTime < $archiveCutoff;
    }

    /**
     * Nur diese Sammler datieren ihre Eintraege nach einem anderen Feld als dem,
     * nach dem sie filtern (Fotos: Filter EXIF-Datum, Datum Upload; Feeds: externe
     * API), und koennen deshalb auch in alten Monaten aktuelle Eintraege liefern.
     */
    protected function collectorMayReachRecentItems(TimelineCollectorInterface $collector): bool
    {
        return $collector instanceof RidePhotoCollector
            || $collector instanceof SocialNetworkFeedItemCollector;
    }

    protected function paginate(): Timeline
    {
        $lastDateTime = new \DateTime();
        $threeMonthDateInterval = new \DateInterval('P3M');
        $lastDateTime->sub($threeMonthDateInterval);

        $counter = [];

        /**
         * @var string $key
         * @var ItemInterface $item
         */
        foreach ($this->items as $key => $item) {
            if (!array_key_exists($item->getTabName(), $counter)) {
                $counter[$item->getTabName()] = 1;
            } else {
                ++$counter[$item->getTabName()];
            }

            if ($item->getDateTime() < $lastDateTime || $counter[$item->getTabName()] > self::MAX_ITEMS) {
                unset($this->items[$key]);
            }
        }

        return $this;
    }

    protected function createContent(): Timeline
    {
        /** @var ItemInterface $item */
        foreach ($this->items as $item) {
            $templateName = $this->templateNameForItem($item);

            if (!array_key_exists($item->getTabName(), $this->contentList)) {
                $this->contentList[$item->getTabName()] = [];
            }

            $this->tolerate(function () use ($item, $templateName): void {
                $this->contentList[$item->getTabName()][] = $this->twigEnvironment->render('Timeline/Items/' . $templateName . '.html.twig', [
                    'item' => $item
                ]);
            }, $item::class);
        }

        return $this;
    }

    /**
     * Die Timeline steht auf der Startseite: Kann ein Teil nicht dargestellt werden,
     * fehlt nur dieser und der Fehler steht im Log. Mit debug bricht sie ab, damit
     * er in Entwicklung und Tests auffaellt.
     */
    private function tolerate(callable $step, string $part): void
    {
        try {
            $step();
        } catch (\Throwable $exception) {
            if ($this->debug) {
                throw $exception;
            }

            $this->logger?->error('Timeline part skipped: {part}', ['part' => $part, 'exception' => $exception]);
        }
    }

    protected function templateNameForItem(ItemInterface $item): string
    {
        $itemFullClassName = get_class($item);

        $itemClassNamespaces = explode('\\', $itemFullClassName);

        $itemClassName = array_pop($itemClassNamespaces);

        $templateName = lcfirst(str_replace('Item', '', $itemClassName));

        return $templateName;
    }

    public function getTimelineContentList(): array
    {
        return $this->contentList;
    }

    protected function checkFeatureStatusForCollector(TimelineCollectorInterface $timelineCollector): bool
    {
        $requiredFeatures = $timelineCollector->getRequiredFeatures();

        if (count($requiredFeatures) > 0) {
            foreach ($requiredFeatures as $requiredFeature) {
                if (!$this->featureManager->isActive($requiredFeature)) {
                    return false;
                }
            }
        }

        return true;
    }
}

