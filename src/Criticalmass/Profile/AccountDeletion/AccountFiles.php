<?php declare(strict_types=1);

namespace App\Criticalmass\Profile\AccountDeletion;

/**
 * Was nach dem Loeschen eines Kontos noch aus dem Dateisystem muss: vor den Aenderungen
 * aus der Datenbank gelesen, geloescht erst nach dem Commit.
 */
final readonly class AccountFiles
{
    /**
     * @param list<string>                                                                               $photoNames      Dateinamen, unter denen Original, Sicherung und Fassungen liegen
     * @param list<string>                                                                               $trackFiles      veroeffentlichte Tracks und offene Uploads
     * @param list<string>                                                                               $photoCandidates offene Foto-Uploads
     * @param list<array{id: int|string, updatedat: ?string, startpoint: ?int, endpoint: ?int, trackfilename: ?string}> $tracks Schluessel der gemerkten Auswertungen
     * @param list<array{id: int|string, filehash: string}>                                              $activities      dito
     */
    public function __construct(
        public int $userId,
        public ?string $profilePhoto,
        public array $photoNames,
        public array $trackFiles,
        public array $photoCandidates,
        public array $tracks,
        public array $activities,
    ) {
    }
}
