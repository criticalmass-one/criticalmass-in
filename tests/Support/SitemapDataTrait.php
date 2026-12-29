<?php declare(strict_types=1);

namespace Tests\Support;

use App\Entity\BlockedCity;
use App\Entity\City;
use App\Entity\CitySlug;
use App\Entity\Ride;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Staedte und Touren fuer die Sitemap-Tests. Die Tests laufen in einer
 * Transaktion, nichts davon bleibt in der Testdatenbank.
 */
trait SitemapDataTrait
{
    abstract protected function em(): EntityManagerInterface;

    protected function createSitemapCity(string $name, string $slug, bool $enabled = true): City
    {
        $citySlug = (new CitySlug())->setSlug($slug);
        $this->em()->persist($citySlug);

        $city = new City();
        $city->setCity($name);
        $city->setTitle('Critical Mass ' . $name);
        $city->setTimezone('Europe/Berlin');
        $city->setEnabled($enabled);
        $city->setLatitude(53.5);
        $city->setLongitude(10.0);

        $city->addSlug($citySlug);
        $citySlug->setCity($city);

        $this->em()->persist($city);
        $this->em()->flush();

        return $city;
    }

    protected function createSitemapRide(City $city, string $utcDateTime, ?string $slug = null, bool $enabled = true): Ride
    {
        $ride = (new Ride())
            ->setCity($city)
            ->setTitle('Sitemap-Testtour')
            ->setDateTime(new \DateTime($utcDateTime, new \DateTimeZone('UTC')))
            ->setSlug($slug)
            ->setEnabled($enabled);

        $this->em()->persist($ride);
        $this->em()->flush();

        return $ride;
    }

    protected function blockSitemapCity(City $city): void
    {
        $blocked = (new BlockedCity())->setCity($city)->setDescription('Gesperrt');

        $this->em()->persist($blocked);
        $this->em()->flush();
    }

    /** Die Spalte laesst NULL zu, der Setter nicht: direkt in die Tabelle. */
    protected function setCityEnabledToNull(City $city): void
    {
        $this->em()->getConnection()->executeStatement('UPDATE city SET enabled = NULL WHERE id = ?', [$city->getId()]);
    }

    /** @param array<string, ?string> $values Spalte => Wert, alles UTC */
    protected function setRideColumns(Ride $ride, array $values): void
    {
        foreach ($values as $column => $value) {
            $this->em()->getConnection()->executeStatement(
                sprintf('UPDATE ride SET %s = ? WHERE id = ?', $column),
                [$value, $ride->getId()]
            );
        }
    }

    /** @param array<string, ?string> $values Spalte => Wert, alles UTC */
    protected function setCityColumns(City $city, array $values): void
    {
        foreach ($values as $column => $value) {
            $this->em()->getConnection()->executeStatement(
                sprintf('UPDATE city SET %s = ? WHERE id = ?', $column),
                [$value, $city->getId()]
            );
        }
    }
}
