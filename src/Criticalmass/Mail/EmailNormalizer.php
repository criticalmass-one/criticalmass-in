<?php declare(strict_types=1);

namespace App\Criticalmass\Mail;

/**
 * Eine Mailadresse, wie sie Formulare liefern, in die Form, unter der wir sie
 * vergleichen und drosseln.
 */
final class EmailNormalizer
{
    private function __construct()
    {
    }

    /**
     * Ohne Leerraum am Rand und klein geschrieben. So legen wir neue Konten an
     * und so suchen wir bestehende (UserRepository::findOneByLoginEmail()).
     */
    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Schluessel fuer Ratenbegrenzer: zusaetzlich ohne "+Zusatz" im lokalen
     * Teil. Alle Schreibweisen, die im selben Postfach landen, teilen sich so
     * einen Zaehler. Zum Versenden taugt der Wert nicht.
     */
    public static function limiterKey(string $email): string
    {
        $email = self::normalize($email);
        $at = strrpos($email, '@');

        if (false === $at) {
            return $email;
        }

        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        $plus = strpos($local, '+');

        if (false !== $plus && $plus > 0) {
            $local = substr($local, 0, $plus);
        }

        return $local . '@' . $domain;
    }
}
