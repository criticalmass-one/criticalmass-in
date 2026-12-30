<?php declare(strict_types=1);

namespace App\Criticalmass\Imagine\DataLoader\AccessPolicy;

use App\Criticalmass\Imagine\Rendition\ClosedPlaceImages;
use App\Criticalmass\Visibility\ContentPlace;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Laesst nur Dateien zu, die als aktuelles Bild eines Datensatzes eingetragen
 * sind (Profilfoto, Stadt-, Tour- und Teaserbild). Diese Bilder sind
 * oeffentlich, solange sie eingetragen sind, Stadt- und Tourbilder ausserdem nur,
 * solange die Stadt offen ist (ContentPlace). Was sonst im Verzeichnis liegt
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

        $builder = $manager
            ->createQueryBuilder()
            ->select('1')
            ->from($this->entityClass, 'e')
            ->where(sprintf('e.%s = :name', $this->fileNameProperty))
            ->setParameter('name', $name)
            ->setMaxResults(1);

        if (\in_array($this->entityClass, ClosedPlaceImages::CLASSES, true)) {
            $builder->andWhere(ContentPlace::openCondition($this->entityClass, 'e'));
        }

        return null !== $builder->getQuery()->getOneOrNullResult();
    }
}
