<?php declare(strict_types=1);

namespace App\Twig\Extension;

use App\Criticalmass\Util\SafeUrl;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Filter fuer Ausgaben, bei denen das Twig-Autoescaping allein nicht reicht.
 *
 * - safe_url: Adressen aus Nutzer- oder Fremddaten (Feeds, Profile, Blog) nur
 *   mit http/https oder seitenintern; sonst null. Twig maskiert Anfuehrungs-
 *   zeichen, ein "javascript:" in einem href aber nicht.
 * - hint_trans: Uebersetzungen, deren Text HTML ist (Hinweis-Dialoge,
 *   messages.*.yml "hint_modal.*.text"). trans() setzt Parameter roh ein; der
 *   Dialog gibt den Text als HTML aus. Deshalb werden hier die Parameter (etwa
 *   ein Stadtname, den jedes Konto aendern kann) vorher maskiert.
 */
class OutputSafetyTwigExtension extends AbstractExtension
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('safe_url', $this->safeUrl(...)),
            new TwigFilter('hint_trans', $this->hintTrans(...)),
        ];
    }

    public function safeUrl(?string $url, bool $allowRelative = false, bool $allowContact = false): ?string
    {
        return SafeUrl::sanitize($url, $allowRelative, $allowContact);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function hintTrans(string $key, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        $escaped = [];

        foreach ($parameters as $name => $value) {
            $escaped[$name] = htmlspecialchars((string) $value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        }

        return $this->translator->trans($key, $escaped, $domain, $locale);
    }
}
