<?php declare(strict_types=1);

namespace App\Model\Frontpage\RideList;

use App\Entity\Ride;

class Day implements \Iterator
{
    protected ?\DateTime $dateTime = null;

    protected array $list = [];

    public function __construct(\DateTime $dateTime)
    {
        $this->dateTime = $dateTime;
    }

    public function addRide(Ride $ride): Day
    {
        $this->list[] = $ride;

        return $this;
    }

    public function current(): Ride
    {
        return current($this->list);
    }

    public function next(): void
    {
        next($this->list);
    }

    public function key(): int
    {
        return key($this->list);
    }

    public function valid(): bool
    {
        return current($this->list) instanceof Ride;
    }

    public function rewind(): void
    {
        reset($this->list);
    }

    public function getDateTime(): \DateTime
    {
        return $this->dateTime;
    }

    public function sort(): Day
    {
        usort($this->list, static fn (Ride $a, Ride $b): int => [self::localTime($a), $a->getCity()->getCity()] <=> [self::localTime($b), $b->getCity()->getCity()]);

        return $this;
    }

    private static function localTime(Ride $ride): string
    {
        $timezone = new \DateTimeZone($ride->getCity()->getTimezone() ?: 'Europe/Berlin');

        return $ride->getDateTime() ? \DateTimeImmutable::createFromInterface($ride->getDateTime())->setTimezone($timezone)->format('H:i') : '';
    }
}
