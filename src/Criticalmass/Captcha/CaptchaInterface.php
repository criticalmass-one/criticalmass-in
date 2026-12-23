<?php declare(strict_types=1);

namespace App\Criticalmass\Captcha;

use Symfony\Component\HttpFoundation\Request;

interface CaptchaInterface
{
    public function checkCaptcha(Request $request): bool;
}
