<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\DataLoader;

use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;

/**
 * Das Bild ist da und darf geladen werden, liegt aber ueber den Grenzen von
 * ImageBombGuard. Nur dieser Fall (und ein Fehler von ImageMagick selbst) ist
 * ein Bildfehler, den sich das RenditionGate merkt; eine Ablehnung durch die
 * Zugriffsregel oder ein fehlendes Original nicht.
 */
final class ImageRejectedException extends NotLoadableException
{
}
