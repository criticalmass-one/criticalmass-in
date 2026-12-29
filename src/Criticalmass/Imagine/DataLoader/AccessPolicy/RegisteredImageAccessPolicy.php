<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\DataLoader\AccessPolicy;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Laesst nur Dateien zu, die als aktuelles Bild eines Datensatzes eingetragen
 * sind (Profilfoto, Stadt-, Tour- und Teaserbild). Diese Bilder sind
 * oeffentlich, solange sie eingetragen sind; was sonst im Verzeichnis liegt
 * (alte, ersetzte oder fremd abgelegte Dateien), bleibt draussen.
 */
final class RegisteredImageAccessPolicy implements ImageAccessPolicyInterface
{
    /**
     * @param class-string $entityClass
     */
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly string $entityClass,
        private readonly string $fileNameProperty = 'imageName',
    ) {
    }

    public function isLoadable(string $name): bool
    {
        $manager = $this->registry->getManagerForClass($this->entityClass);

        if (!$manager instanceof EntityManagerInterface) {
            return false;
        }

        $result = $manager
            ->createQueryBuilder()
            ->select('1')
            ->from($this->entityClass, 'e')
            ->where(sprintf('e.%s = :name', $this->fileNameProperty))
            ->setParameter('name', $name)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $result;
    }
}
