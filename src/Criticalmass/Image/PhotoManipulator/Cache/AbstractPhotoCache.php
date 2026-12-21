<?php declare(strict_types=1);

namespace App\Criticalmass\Image\PhotoManipulator\Cache;

use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use Vich\UploaderBundle\Templating\Helper\UploaderHelper;

abstract class AbstractPhotoCache implements PhotoCacheInterface
{
    public function __construct(
        protected readonly UploaderHelper $uploaderHelper,
        protected readonly CacheManager $cacheManager,
        protected readonly FilterService $filterService,
    ) {
    }
}
