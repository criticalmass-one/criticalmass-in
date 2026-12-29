<?php declare(strict_types=1);

namespace App\Model\RideGenerator;

use App\Entity\City;
use App\Entity\CityCycle;
use App\Validator\Constraint\ExecutorDateTime;
use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Zeitraum, fuer den der ride-generator Touren eines Zyklus vorschlaegt.
 *
 * Der Zeitraum ist nach beiden Seiten gedeckelt (F9): Jede Tour, die der Generator
 * vorschlaegt, landet auf Wunsch in der Datenbank, und loeschen wollen wir sie dort
 * nicht mehr. Ohne Grenze erzeugte ein einziger POST Touren ueber Jahrzehnte.
 * Die Grenzen gelten auch fuer den Speichern-Schritt, der den Zeitraum als
 * Zeitstempel zurueckbekommt — dort wird dieses Objekt deshalb erneut validiert.
 */
#[ExecutorDateTime]
class CycleExecutable
{
    /**
     * Frühester Beginn: Anfang des laufenden Monats. Rückwirkend angelegte Touren
     * verfälschen Statistik, Jahresrückblick und Aktivitätswert; wer Vergangenes
     * nachtragen muss, nimmt den Konsolenbefehl criticalmass:cycles:generate-rides.
     */
    public const string EARLIEST_FROM = 'first day of this month midnight';

    /** Spätestes Ende: Ende des Monats in zwölf Monaten. */
    public const string LATEST_UNTIL = 'last day of +12 months 23:59:59';

    protected ?string $citySlug = null;

    #[Ignore]
    protected ?City $city = null;

    #[Ignore]
    protected ?CityCycle $cityCycle = null;

    #[Assert\NotNull]
    #[Assert\GreaterThanOrEqual(self::EARLIEST_FROM, message: 'Touren können frühestens ab Anfang dieses Monats angelegt werden.')]
    protected ?\DateTime $fromDate = null;

    #[Assert\NotNull]
    #[Assert\LessThanOrEqual(self::LATEST_UNTIL, message: 'Touren können maximal zwölf Monate im Voraus angelegt werden.')]
    protected ?\DateTime $untilDate = null;

    public function __construct()
    {
        $this->fromDate = new \DateTime();
        $this->untilDate = new \DateTime();
    }

    public function getFromDate(): ?\DateTime
    {
        return $this->fromDate;
    }

    public function setFromDate(?\DateTime $fromDate = null): self
    {
        $this->fromDate = $fromDate;

        return $this;
    }

    public function getUntilDate(): ?\DateTime
    {
        return $this->untilDate;
    }

    public function setUntilDate(?\DateTime $untilDate = null): self
    {
        $this->untilDate = $untilDate;

        return $this;
    }

    public function setCitySlug(?string $citySlug): self
    {
        $this->citySlug = $citySlug;

        return $this;
    }

    public function getCitySlug(): ?string
    {
        return $this->citySlug;
    }

    public function getCity(): ?City
    {
        return $this->city;
    }

    public function setCity(?City $city): self
    {
        $this->city = $city;

        return $this;
    }

    public function getCityCycle(): ?CityCycle
    {
        return $this->cityCycle;
    }

    public function setCityCycle(?CityCycle $cityCycle): self
    {
        $this->cityCycle = $cityCycle;

        return $this;
    }
}
