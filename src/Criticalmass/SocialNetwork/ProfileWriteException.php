<?php declare(strict_types=1);

namespace App\Criticalmass\SocialNetwork;

final class ProfileWriteException extends \RuntimeException
{
    public function __construct(public readonly ProfileWriteRefusal $refusal)
    {
        parent::__construct($refusal->message());
    }
}
