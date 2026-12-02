<?php

namespace App\Providers;

use App\Survey\PlatformProbe;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PlatformProbe::class, fn (): PlatformProbe => new PlatformProbe(
            (string) config('survey.company_url'),
            (int) config('survey.platform_cache_ttl'),
        ));
    }

    public function boot(): void
    {
        // 公开填写接口：按真实客户端 IP 限流（网关 bridge 透传 X-Forwarded-For，trustProxies 已含 127.0.0.1）
        RateLimiter::for('survey-public', function (Request $request) {
            return Limit::perMinute((int) config('survey.public_rate_per_minute'))->by('pub:'.$request->ip());
        });
        // 提交：同一 IP 每分钟最多 12 份，防脚本灌水
        RateLimiter::for('survey-submit', function (Request $request) {
            return Limit::perMinute(12)->by('submit:'.$request->ip());
        });
    }
}
