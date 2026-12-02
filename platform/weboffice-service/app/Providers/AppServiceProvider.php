<?php

namespace App\Providers;

use App\WebOffice\LinkSigner;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 直链签名密钥：从 APP_KEY 派生，不另外配
        $this->app->singleton(LinkSigner::class, function (): LinkSigner {
            $key = (string) config('app.key');
            if (str_starts_with($key, 'base64:')) {
                $key = (string) base64_decode(substr($key, 7), true);
            }

            return new LinkSigner(hash('sha256', 'weboffice-link:'.$key, true));
        });
    }

    public function boot(): void
    {
        //
    }
}
