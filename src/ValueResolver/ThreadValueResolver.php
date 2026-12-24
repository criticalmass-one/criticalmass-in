<?php declare(strict_types=1);

namespace App\ValueResolver;

use App\Entity\Thread;
use App\EntityInterface\PostableInterface;
use App\Repository\ThreadRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ThreadValueResolver implements ValueResolverInterface
{
    use RequestParameterTrait;

    public function __construct(
        private readonly ManagerRegistry $registry
    ) {

    }

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if ($argument->getType() !== Thread::class && $argument->getType() !== PostableInterface::class) {
            return [];
        }

        $slug = $this->getRequestParameter($request, 'threadSlug');
        $repository = $this->registry->getRepository(Thread::class);

        // Aeltestes Thema zuerst, damit Bestandsdubletten immer dasselbe Thema liefern (F20).
        $thread = \is_string($slug) && '' !== $slug && $repository instanceof ThreadRepository
            ? $repository->findOneBySlugOldestFirst($slug)
            : null;

        if (!$thread && !$argument->isNullable()) {
            throw new NotFoundHttpException('Thread not found');
        }

        return [$thread];
    }
}
