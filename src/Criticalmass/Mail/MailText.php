<?php declare(strict_types=1);

namespace App\Criticalmass\Mail;

use Symfony\Component\Mime\Address;

/**
 * Was Nutzer geschrieben haben, landet nur entschaerft in einer Mail von
 * criticalmass.in.
 *
 * Unsere Mails tragen eine gueltige SPF/DKIM-Signatur. Ein Text, den jemand
 * anders verfasst hat, wirkt darin wie eine Nachricht der Seite selbst. Deshalb:
 * nie im Betreff, nie im Absendernamen, im Text nur gekuerzt, ohne Steuerzeichen
 * und ohne Links, die ein Mailprogramm anklickbar machen wuerde.
 */
final class MailText
{
    public const string LINK_PLACEHOLDER = '[Link entfernt]';

    private const string URL_PATTERN = '~
        (?:https?|ftp)://\S+                                  # mit Schema
        | \bwww\.\S+                                          # www.irgendwas
        | \b(?:[\p{L}\p{N}-]+\.)+[\p{L}]{2,}(?::\d+)?(?:/\S*)? # nackte Domain, gern mit Pfad
    ~xiu';

    private function __construct()
    {
    }

    /**
     * Eine Zeile Klartext: ohne HTML, Steuerzeichen und Links, Leerraum
     * zusammengefasst, hoechstens $maxLength Zeichen.
     */
    public static function excerpt(?string $text, int $maxLength): string
    {
        $text = strip_tags((string) $text);
        $text = html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        // Steuer- und Formatzeichen (u. a. Zeilenumbrueche, Richtungswechsel), die
        // im Betreff oder als unsichtbare Zeichen Unfug treiben koennten.
        $text = preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $text) ?? '';
        $text = preg_replace(self::URL_PATTERN, self::LINK_PLACEHOLDER, $text) ?? '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, max(0, $maxLength - 2))) . ' …';
    }

    /**
     * Die Empfaengeradresse als Address-Objekt. Anders als ein String, den
     * Address::create() zerlegt, nimmt dieser Weg keine Form "Name <adresse>"
     * an: Was nicht genau eine gueltige Adresse ist, wirft eine Exception.
     */
    public static function recipient(string $email): Address
    {
        return new Address(trim($email));
    }
}
