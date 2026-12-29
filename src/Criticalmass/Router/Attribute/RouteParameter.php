<?php declare(strict_types=1);

namespace App\Criticalmass\Router\Attribute;

/** Wiederholbar: Eine Mini-Mass zieht aus ihrer Tour das Datum und die Stadt. */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::IS_REPEATABLE)]
class RouteParameter implements AttributeInterface
{
    public function __construct(
        private ?string $name = null,
        private ?string $dateFormat = null
    )
    {

    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function getDateFormat(): ?string
    {
        return $this->dateFormat;
    }
}
