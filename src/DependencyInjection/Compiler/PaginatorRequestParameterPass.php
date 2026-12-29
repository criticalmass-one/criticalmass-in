<?php declare(strict_types=1);

namespace App\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * KnpPaginator reads sort, direction, filterField and filterValue from the
 * query string of every request and applies them to any query passed to
 * paginate(), on every mapped field of every joined entity. Nothing in this
 * application uses that, so the two subscribers are removed for good.
 */
class PaginatorRequestParameterPass implements CompilerPassInterface
{
    private const array SUBSCRIBER_IDS = [
        'knp_paginator.subscriber.sortable',
        'knp_paginator.subscriber.filtration',
    ];

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        foreach (self::SUBSCRIBER_IDS as $id) {
            if ($container->hasDefinition($id)) {
                $container->removeDefinition($id);
            }
        }
    }
}
