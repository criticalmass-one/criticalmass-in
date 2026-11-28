<?php declare(strict_types=1);

namespace App\Criticalmass\OrderedEntities;

use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Order;
use MalteHuebner\OrderedEntitiesBundle\CriteriaBuilder\CriteriaBuilder;
use MalteHuebner\OrderedEntitiesBundle\CriteriaBuilder\CriteriaBuilderInterface;
use MalteHuebner\OrderedEntitiesBundle\OrderedEntityInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Laesst previous_entity()/next_entity() nur noch eine Zeile holen.
 *
 * Das Bundle sortiert alle frueheren (bzw. spaeteren) Eintraege und nimmt im
 * Manager per array_pop() den letzten. Ohne LIMIT laedt so jede Fotoseite
 * alle uebrigen Fotos der Tour. Mit umgedrehter Sortierung ist der gesuchte
 * Eintrag der erste, ein LIMIT 1 genuegt, und array_pop() auf der Liste mit
 * einem Element liefert genau ihn.
 */
#[AsDecorator(decorates: CriteriaBuilder::class)]
class LimitedCriteriaBuilder implements CriteriaBuilderInterface
{
    public function __construct(
        #[AutowireDecorated]
        private readonly CriteriaBuilderInterface $inner
    ) {
    }

    public function build(OrderedEntityInterface $orderedEntity, string $direction): Criteria
    {
        $criteria = $this->inner->build($orderedEntity, $direction);

        // Ohne Sortierung gibt es kein "erstes" Element, das dem bisherigen
        // array_pop() entspraeche; dann bleibt alles wie im Bundle.
        if ([] === $criteria->orderings()) {
            return $criteria;
        }

        $flipped = [];

        foreach ($criteria->orderings() as $field => $order) {
            $flipped[$field] = Order::Ascending === $order ? Order::Descending : Order::Ascending;
        }

        return $criteria
            ->orderBy($flipped)
            ->setMaxResults(1);
    }
}
