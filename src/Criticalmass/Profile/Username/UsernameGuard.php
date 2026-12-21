<?php declare(strict_types=1);

namespace App\Criticalmass\Profile\Username;

use App\Entity\User;
use App\Repository\UserRepository;

/**
 * Benutzernamen sind die Anzeige eines Kontos in Forum, Statusbeitraegen und
 * Profilseiten. Bis 12/2026 durfte jedes Konto jeden Namen tragen, auch den des
 * Betreibers (F36). Neue oder geaenderte Namen duerfen deshalb mit keinem
 * bestehenden kollidieren — verglichen nicht buchstabengetreu, sondern ueber
 * einen Schluessel, der Schreibweise, Unicode-Varianten und Satzzeichen einebnet.
 *
 * Bestehende Dubletten bleiben unangetastet; geprueft wird nur, wer seinen
 * Namen neu setzt.
 */
class UsernameGuard
{
    /**
     * Woerter, die eine Funktion auf criticalmass.in vortaeuschen. Verglichen wird
     * jedes Wort des Namens fuer sich (nach normalize()).
     */
    private const array RESERVED_WORDS = [
        'admin', 'administrator', 'administration', 'administratorin',
        'moderator', 'moderatorin', 'moderation', 'mod',
        'support', 'sysadmin', 'webmaster', 'staff', 'system', 'root', 'team',
    ];

    /** Namen, die die Plattform selbst vortaeuschen (nach key()). */
    private const array RESERVED_KEYS = ['criticalmassin', 'criticalmassone', 'criticalmassteam'];

    /** USPOOF_RESTRICTION_LEVEL aus ICU; PHP bietet dafuer keine Konstante an. */
    private const int SPOOF_RESTRICTION_LEVEL = 16;

    public function __construct(private readonly UserRepository $userRepository)
    {
    }

    /**
     * NFKC, Kleinschreibung, Steuer- und unsichtbare Zeichen raus, Leerraum
     * zusammengefasst. Aus „ＡＤＭＩＮ“ wird „admin“, aus „Max\u{200B}Mustermann“
     * „maxmustermann“.
     */
    public static function normalize(string $username): string
    {
        $normalized = \Normalizer::normalize($username, \Normalizer::FORM_KC);

        if (false === $normalized) {
            $normalized = $username;
        }

        $normalized = mb_convert_case($normalized, MB_CASE_FOLD, 'UTF-8');
        $normalized = (string) preg_replace('/[\p{Cc}\p{Cf}]+/u', '', $normalized);
        $normalized = (string) preg_replace('/\s+/u', ' ', $normalized);

        return trim($normalized);
    }

    /**
     * Vergleichsschluessel: normalize(), Diakritika abgetragen (Latin-ASCII), dann
     * nur Buchstaben und Ziffern. „Malte_Hübner“, „malte hubner“ und „MALTE.HUBNER“
     * ergeben denselben Schluessel. Besteht ein Name nur aus Zeichen ohne Buchstabe
     * oder Ziffer (etwa Emoji), bleibt der normalisierte Name der Schluessel.
     */
    public static function key(string $username): string
    {
        $normalized = self::normalize($username);
        $ascii = $normalized;

        if (class_exists(\Transliterator::class)) {
            $transliterator = \Transliterator::create('Latin-ASCII');
            $ascii = null !== $transliterator ? (string) $transliterator->transliterate($normalized) : $normalized;
        }

        $key = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $ascii);

        return '' === $key ? $normalized : $key;
    }

    public function isReserved(string $username): bool
    {
        if (\in_array(self::key($username), self::RESERVED_KEYS, true)) {
            return true;
        }

        $words = preg_split('/[^\p{L}\p{N}]+/u', self::normalize($username), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return [] !== array_intersect($words, self::RESERVED_WORDS);
    }

    /**
     * Mischt der Name Schriften so, dass er einem anderen zum Verwechseln aehnlich
     * sehen kann (etwa ein kyrillisches „а“ in einem lateinischen Namen)?
     */
    public function isConfusable(string $username): bool
    {
        if (!class_exists(\Spoofchecker::class)) {
            return false;
        }

        // MODERATELY_RESTRICTIVE: Latein darf mit einer weiteren Schrift zusammen stehen
        // (Han, Arabisch, …), nur nicht mit Kyrillisch, Griechisch oder Cherokee — genau
        // den Schriften mit lateinisch aussehenden Buchstaben. Rein kyrillische oder
        // griechische Namen bleiben erlaubt.
        $checker = new \Spoofchecker();
        $checker->setChecks(self::SPOOF_RESTRICTION_LEVEL | \Spoofchecker::INVISIBLE);
        $checker->setRestrictionLevel(\Spoofchecker::MODERATELY_RESTRICTIVE);

        return $checker->isSuspicious(self::normalize($username));
    }

    /**
     * Traegt ein anderes Konto einen Namen mit demselben Schluessel?
     *
     * Der voreingestellte Name neuer Konten ist davon ausgenommen, den tragen
     * tausende. Geprueft wird in PHP gegen alle Namen: PostgreSQL kennt zwar
     * normalize(), die Transliteration aber nicht, und es sind nur einige tausend
     * Zeilen, gelesen nur beim Aendern eines Namens.
     */
    public function isTaken(string $username, ?User $except = null): bool
    {
        $key = self::key($username);

        if (self::key(User::DEFAULT_USERNAME) === $key) {
            return false;
        }

        $rows = $this->userRepository
            ->createQueryBuilder('u')
            ->select('u.id', 'u.username')
            ->where('u.username IS NOT NULL')
            ->getQuery()
            ->getArrayResult();

        foreach ($rows as $row) {
            if (null !== $except && null !== $except->getId() && (int) $row['id'] === $except->getId()) {
                continue;
            }

            if (self::key((string) $row['username']) === $key) {
                return true;
            }
        }

        return false;
    }
}
