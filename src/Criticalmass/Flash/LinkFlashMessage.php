<?php declare(strict_types=1);

namespace App\Criticalmass\Flash;

/**
 * Flash-Meldung mit Link. Flash/_message.html.twig gibt Text und Link aus.
 *
 * Jede andere Stelle, die Meldungen schlicht mit {{ message }} ausgibt (etwa der
 * v2-Rahmen), bekommt über __toString() lesbaren Text samt Adresse statt „Array“
 * oder einer Array-to-string-Warnung. Text und Linktext sind bereits übersetzt.
 */
final class LinkFlashMessage implements \Stringable
{
    public function __construct(
        public readonly string $text,
        public readonly string $url,
        public readonly string $linkText,
    ) {
    }

    public function __toString(): string
    {
        return sprintf('%s %s', $this->text, $this->url);
    }
}
