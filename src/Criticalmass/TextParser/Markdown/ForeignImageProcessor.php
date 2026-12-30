<?php declare(strict_types=1);

namespace App\Criticalmass\TextParser\Markdown;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerInterface;

/**
 * Bilder von fremden Servern werden zu Links: Wer eine Seite aufruft, soll nicht
 * nebenbei Anfragen an Dritte schicken. Bilder von den eigenen Hosts bleiben Bilder.
 */
final class ForeignImageProcessor
{
    /** Hosts, auf denen criticalmass.in selbst laeuft, samt Subdomains. */
    public const string OWN_HOST_PATTERN = '(?:[a-z0-9-]+\.)*criticalmass\.(?:in|one)';

    /**
     * Bewusst eine Positivliste: Was hier nicht eindeutig passt, wird zum Link.
     * Erlaubt sind Bilddateien auf eigenen Adressen und unter Pfaden ab der Wurzel,
     * dazu eingebettete Bilddaten. Andere eigene Seiten koennen weiterleiten, auch zu
     * Dritten, und sind keine Bilder.
     */
    private const string OWN_IMAGE_PATTERN = '~\A(?:'
        . '(?:https?://' . self::OWN_HOST_PATTERN . '(?::\d+)?)?/(?![/\\\\\s])[^?#\\\\\s]*\.(?:jpe?g|png|gif|webp|svg)(?:[?#]|\z)'
        . '|data:image/(?:png|gif|jpeg|webp)[;,]'
        . ')~i';

    public function __invoke(DocumentParsedEvent $event): void
    {
        $replacements = [];
        $linkDepth = 0;
        $imageDepth = 0;
        $walker = $event->getDocument()->walker();

        // Erst sammeln, dann ersetzen: Der Baum darf sich beim Durchlaufen nicht aendern.
        while (null !== $step = $walker->next()) {
            $node = $step->getNode();

            if ($node instanceof Link) {
                $linkDepth += $step->isEntering() ? 1 : -1;
            }

            if (!$node instanceof Image) {
                continue;
            }

            // Ein Bild im Beschreibungstext eines Bildes wird ohnehin nur als Text ausgegeben.
            if ($step->isEntering() && 0 === $imageDepth && 1 !== preg_match(self::OWN_IMAGE_PATTERN, $node->getUrl())) {
                $replacements[] = [$node, $this->replacement($node, $linkDepth > 0)];
            }

            $imageDepth += $step->isEntering() ? 1 : -1;
        }

        foreach ($replacements as [$image, $replacement]) {
            $image->replaceWith($replacement);
        }
    }

    private function replacement(Image $image, bool $insideLink): Node
    {
        $label = $this->plainText($image);
        $label = '' === trim($label) ? $image->getUrl() : $label;

        // Ein Link im Link ist kein gueltiges HTML; der aeussere gewinnt.
        return $insideLink ? new Text($label) : new Link($image->getUrl(), $label, $image->getTitle());
    }

    private function plainText(Image $image): string
    {
        $text = '';

        foreach ($image->iterator() as $node) {
            if ($node instanceof StringContainerInterface) {
                $text .= $node->getLiteral();
            } elseif ($node instanceof Newline) {
                $text .= ' ';
            }
        }

        return $text;
    }
}
