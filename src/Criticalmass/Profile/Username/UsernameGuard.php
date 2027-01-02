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
    /** So viel fasst die Spalte; laengere Namen prueft niemand erst. */
    public const int MAX_LENGTH = 255;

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

    /**
     * Zeichen, die man in einem Namen nicht sieht oder die seine Schreibrichtung
     * aendern: Steuer- und Formatzeichen, alles „standardmaessig Ignorierbare“ (Hangul-
     * Fuellzeichen, Variantenselektoren), Zeilen- und Absatztrenner, leeres Braille-Feld.
     */
    private const string INVISIBLE = '\p{Cc}\p{Cf}\p{DI}\x{2028}\x{2029}\x{2800}';

    /**
     * Davon noetig fuer die Darstellung: Verbinder und Selektor in Emoji („👩‍🚒“, „❤️“,
     * „1️⃣“), dazu die Verbinder zwischen Buchstaben von Schriften, die sie zur
     * Rechtschreibung brauchen (Persisch, indische Schriften).
     */
    private const string NEEDED_JOINERS = '/(?<=[\p{Extended_Pictographic}\p{Emoji_Modifier}\x{FE0F}])\x{200D}(?=\p{Extended_Pictographic})'
        . '|(?<=\p{Extended_Pictographic})\x{FE0F}|(?<=[0-9#*])\x{FE0F}(?=\x{20E3})'
        . '|(?<=[\p{Arabic}\p{Devanagari}\p{Bengali}\p{Gurmukhi}\p{Gujarati}\p{Oriya}\p{Tamil}\p{Telugu}\p{Kannada}\p{Malayalam}\p{Sinhala}])[\x{200C}\x{200D}](?=[\p{L}\p{M}])/u';

    private static ?\Transliterator $transliterator = null;

    private ?\Spoofchecker $spoofchecker = null;

    public function __construct(private readonly UserRepository $userRepository)
    {
    }

    /**
     * NFKC ohne Steuer- und unsichtbare Zeichen, noch in Originalschreibung: der Name,
     * wie ihn andere sehen.
     */
    private static function displayed(string $username): string
    {
        $normalized = \Normalizer::normalize($username, \Normalizer::FORM_KC);

        return (string) preg_replace('/[' . self::INVISIBLE . ']+/u', '', false === $normalized ? $username : $normalized);
    }

    /**
     * Enthaelt der Name Zeichen, die man nicht sieht oder die ihn anders anordnen, als
     * er gespeichert ist? Auch ein Name, der kein gueltiges UTF-8 ist, zaehlt dazu.
     */
    public static function hasInvisibleCharacters(string $username): bool
    {
        return 0 !== preg_match('/[' . self::INVISIBLE . ']/u', preg_replace(self::NEEDED_JOINERS, '', $username) ?? $username);
    }

    /**
     * NFKC, Kleinschreibung, Steuer- und unsichtbare Zeichen raus, Leerraum
     * zusammengefasst. Aus „ＡＤＭＩＮ“ wird „admin“, aus „Max\u{200B}Mustermann“
     * „maxmustermann“.
     */
    public static function normalize(string $username): string
    {
        $normalized = mb_convert_case(self::displayed($username), MB_CASE_FOLD, 'UTF-8');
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
            self::$transliterator ??= \Transliterator::create('Latin-ASCII');
            $ascii = null !== self::$transliterator ? (string) self::$transliterator->transliterate($normalized) : $normalized;
        }

        $key = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $ascii);

        return '' === $key ? $normalized : $key;
    }

    /**
     * Skelett fuer den Vergleich mit anderen Namen und mit reservierten Woertern:
     * key(), dazu die deutschen Ersatzschreibungen (ue/ae/oe wie u/a/o, weil
     * Latin-ASCII aus „ü“ ein „u“ macht) und lateinische Zeichen, die in der
     * Systemschrift kaum zu unterscheiden sind: i, l, 1 und | gelten als l, 0 als o,
     * rn als m, vv als w. „MaItehuebner“, „Malte Hübner“ und „Ma1te Huebner“ ergeben
     * dasselbe Skelett, ebenso „Adrnin“, „Admln“ und „admin“.
     *
     * Das Skelett ist bewusst grob: Es lehnt im Zweifel einen Namen zu viel ab
     * (etwa „Jol“ neben „Joel“), nie einen zu wenig.
     */
    public static function skeleton(string $username): string
    {
        $skeleton = self::key($username);
        $skeleton = str_replace(['ue', 'ae', 'oe'], ['u', 'a', 'o'], $skeleton);
        $skeleton = str_replace(['rn', 'vv'], ['m', 'w'], $skeleton);

        return strtr($skeleton, ['i' => 'l', '1' => 'l', '|' => 'l', '0' => 'o']);
    }

    /**
     * Reserviert ist ein Name, wenn ein Wort oder bis zu drei aufeinanderfolgende
     * Woerter (auch aus CamelCase) im Skelett einem reservierten Wort oder der
     * Plattform entsprechen. So fallen „m0derator“, „Adrnin“, „AdminTeam“ und
     * „criticalmass-in-official“, „Badminton-Fan“ und „Critical Mass Innsbruck“
     * dagegen nicht. Woerter aus anderen Schriften zaehlen mit, wenn sie wie ein
     * reserviertes aussehen ({@see self::looksLike()}).
     */
    public function isReserved(string $username): bool
    {
        $reserved = array_map(self::skeleton(...), [...self::RESERVED_WORDS, ...self::RESERVED_KEYS]);

        if (\in_array(self::skeleton($username), $reserved, true)) {
            return true;
        }

        // In Originalschreibung, damit CamelCase sichtbar bleibt.
        $displayed = (string) preg_replace('/(?<=\p{Ll})(?=\p{Lu})/u', ' ', self::displayed($username));

        $words = preg_split('/[^\p{L}\p{N}]+/u', $displayed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $count = \count($words);

        for ($start = 0; $start < $count; ++$start) {
            for ($length = 1; $length <= 3 && $start + $length <= $count; ++$length) {
                $window = implode('', \array_slice($words, $start, $length));

                if (\in_array(self::skeleton($window), $reserved, true) || $this->looksReserved($window)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Fuer Namen aus ASCII genuegt das Skelett.
     */
    private function looksReserved(string $window): bool
    {
        if (mb_check_encoding($window, 'ASCII')) {
            return false;
        }

        return array_any(
            [...self::RESERVED_WORDS, ...self::RESERVED_KEYS],
            fn (string $reserved): bool => $this->looksLike($window, ucfirst($reserved)),
        );
    }

    /**
     * Haelt der ICU-Spoofchecker beide Namen fuer verwechselbar (UTS #39)? Verglichen
     * wird, wie sie dastehen, dazu klein und gross geschrieben: Manche Buchstaben
     * gleichen sich nur in einer der Formen (kyrillisch „ТОМ“ und lateinisch „TOM“).
     */
    private function looksLike(string $a, string $b): bool
    {
        if (!class_exists(\Spoofchecker::class)) {
            return false;
        }

        $this->spoofchecker ??= new \Spoofchecker();
        $a = self::displayed($a);
        $b = self::displayed($b);

        foreach ([
            static fn (string $name): string => $name,
            static fn (string $name): string => mb_convert_case($name, MB_CASE_FOLD, 'UTF-8'),
            static fn (string $name): string => mb_strtoupper($name, 'UTF-8'),
        ] as $form) {
            if ($this->spoofchecker->areConfusable($form($a), $form($b))) {
                return true;
            }
        }

        return false;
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
     * Traegt ein anderes Konto einen Namen mit demselben Skelett oder einen, der
     * genauso aussieht ({@see self::looksLike()})?
     *
     * Der voreingestellte Name neuer Konten ist davon ausgenommen, den tragen
     * tausende. Geprueft wird in PHP gegen alle Namen: PostgreSQL kennt zwar
     * normalize(), die Transliteration aber nicht, und es sind nur einige tausend
     * Zeilen, gelesen nur beim Aendern eines Namens. Damit zwei Konten denselben
     * Namen nicht gleichzeitig bekommen, vorher UserRepository::lockUsernames() in der
     * Transaktion aufrufen, die ihn speichert. Ein eindeutiger Index taugt dafuer
     * nicht: Verwechselbar sind Paare, und der Bestand enthaelt Dubletten.
     */
    public function isTaken(string $username, ?User $except = null): bool
    {
        if (self::key(User::DEFAULT_USERNAME) === self::key($username)) {
            return false;
        }

        $skeleton = self::skeleton($username);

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

            $other = (string) $row['username'];

            if (self::skeleton($other) === $skeleton) {
                return true;
            }

            if ($this->looksLike($username, $other)) {
                return true;
            }
        }

        return false;
    }
}
