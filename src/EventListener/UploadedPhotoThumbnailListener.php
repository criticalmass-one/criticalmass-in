<?php declare(strict_types=1);

namespace App\EventListener;

use App\Criticalmass\Image\HiddenPhoto\PrivatePhotoRenderer;
use App\Entity\Photo;
use App\Event\Photo\PhotoUploadedEvent;
use Liip\ImagineBundle\Service\FilterService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Berechnet die Vorschaubilder hochgeladener Fotos nach dem Senden der Antwort.
 *
 * Eine Galerieseite fragt bis zu 32 Vorschaubilder auf einmal ab, das
 * RenditionGate laesst fuer Besucher aber nur wenige Erstberechnungen zugleich zu.
 * Die grossen Fassungen ruft eine Seite einzeln ab, sie entstehen weiter dort.
 *
 * Laeuft nach den anderen Aufraeumarbeiten der Anfrage. Was in BUDGET_SECONDS
 * nicht fertig wird, entsteht beim ersten Aufruf.
 */
#[AsEventListener(event: PhotoUploadedEvent::NAME, method: 'onPhotoUploaded')]
#[AsEventListener(event: KernelEvents::TERMINATE, method: 'renderThumbnails', priority: -512)]
class UploadedPhotoThumbnailListener
{
    private const string FILTER = 'gallery_photo_thumb';

    public const float BUDGET_SECONDS = 60.0;

    /** @var list<Photo> */
    private array $uploaded = [];

    /**
     * Beides erst bei Bedarf: kernel.terminate laeuft bei jeder Anfrage.
     *
     * @param \Closure(): FilterService        $filterService
     * @param \Closure(): PrivatePhotoRenderer $privateRenderer
     */
    public function __construct(
        #[AutowireServiceClosure('liip_imagine.service.filter')]
        private readonly \Closure $filterService,
        #[AutowireServiceClosure(PrivatePhotoRenderer::class)]
        private readonly \Closure $privateRenderer,
        private readonly LoggerInterface $logger,
        private readonly float $budgetSeconds = self::BUDGET_SECONDS,
    ) {
    }

    public function onPhotoUploaded(PhotoUploadedEvent $event): void
    {
        $this->uploaded[] = $event->getPhoto();
    }

    public function renderThumbnails(): void
    {
        $uploaded = $this->uploaded;
        $this->uploaded = [];

        if ([] === $uploaded) {
            return;
        }

        // Nur verlaengern, nie einfuehren: Auf der Kommandozeile gibt es keine Grenze.
        if (0 < (int) ini_get('max_execution_time')) {
            set_time_limit((int) ceil($this->budgetSeconds) + 30);
        }

        $deadline = microtime(true) + $this->budgetSeconds;

        foreach ($uploaded as $photo) {
            if (microtime(true) >= $deadline) {
                return;
            }

            $name = (string) $photo->getImageName();

            if ('' === $name || !$photo->isEnabled() || $photo->isDeleted()) {
                continue;
            }

            try {
                if ($photo->isPubliclyVisible()) {
                    ($this->filterService)()->warmUpCache($name, self::FILTER);
                } else {
                    // Tour mit eingeschraenktem Fotozugriff: ueber die private Bildroute.
                    ($this->privateRenderer)()->render($photo, self::FILTER);
                }
            } catch (\Throwable $exception) {
                // Der Upload ist gespeichert; das Vorschaubild entsteht sonst beim ersten Aufruf.
                $this->logger->notice('Thumbnail of an uploaded photo could not be rendered ahead', ['photo' => $photo->getId(), 'exception' => $exception]);
            }
        }
    }
}
