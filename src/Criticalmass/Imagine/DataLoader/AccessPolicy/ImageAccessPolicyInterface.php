<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\DataLoader\AccessPolicy;

interface ImageAccessPolicyInterface
{
    /**
     * Darf die Datei mit diesem Namen (relativ zum Speicher des Filters)
     * gerendert werden?
     */
    public function isLoadable(string $name): bool;
}
