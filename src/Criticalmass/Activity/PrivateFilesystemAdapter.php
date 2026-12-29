<?php declare(strict_types=1);

namespace App\Criticalmass\Activity;

use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;

/**
 * Ein Dateispeicher, dessen Verzeichnis nur der Besitzer des Prozesses betreten darf —
 * unabhängig von der umask, nach der sich Symfonys Adapter sonst richtet.
 */
class PrivateFilesystemAdapter extends FilesystemAdapter
{
    public function __construct(string $namespace, int $defaultLifetime, string $directory, ?MarshallerInterface $marshaller = null)
    {
        if (!is_dir($directory)) {
            @mkdir($directory, 0700, true);
        } elseif (0700 !== (fileperms($directory) & 0777)) {
            @chmod($directory, 0700);
        }

        parent::__construct($namespace, $defaultLifetime, $directory, $marshaller);
    }
}
