<?php

namespace App\Domain\Auth;

use Illuminate\Support\Facades\Log;

class LogSmsSender implements SmsSender
{
    public function send(string $mobile, string $scene, string $code): void
    {
        Log::info('SMS verification code sent', [
            'mobile' => $mobile,
            'scene' => $scene,
            'code' => $code,
        ]);
    }
}
