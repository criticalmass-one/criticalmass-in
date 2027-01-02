<?php declare(strict_types=1);

namespace App\Criticalmass\SocialNetwork;

/** Warum ein Social-Media-Profil nicht gespeichert wurde. */
enum ProfileWriteRefusal
{
    case Identifier;
    case AddLimit;
    case ChangeLimit;
    case Busy;
    case Foreign;

    /** Text fuer Webseite und MCP. */
    public function message(): string
    {
        return match ($this) {
            self::Identifier => 'Bitte gib eine vollständige Adresse an, zum Beispiel https://www.instagram.com/criticalmass.',
            self::AddLimit => 'Du hast heute schon sehr viele Profile eingetragen. Morgen geht es wieder.',
            self::ChangeLimit => 'Du hast heute schon sehr viele Profile geändert. Morgen geht es wieder.',
            self::Busy => 'Das Profil wird gerade von jemand anderem geändert. Bitte versuche es gleich noch einmal.',
            self::Foreign => 'Dieses Profil gehört zu einem anderen Konto.',
        };
    }
}
