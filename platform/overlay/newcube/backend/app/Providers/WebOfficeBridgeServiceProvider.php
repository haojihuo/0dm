<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\WebOfficeBridgeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * WebOffice 微服务接入（overlay 新增文件）。由 AiBridgeServiceProvider::register() 顺带注册，
 * 不再往 bootstrap/providers.php 加锚点。
 *
 * 只注册 /api/v1/weboffice/* 透传路由 → weboffice-service /api/v1/weboffice/*，
 * 鉴权 / 企业上下文 / 套餐守卫复用网关既有中间件别名。
 *
 * 配置来自 .env（不入库、不改 config/*.php）：
 *   ATOMIC_WEBOFFICE_URL=http://127.0.0.1:9214
 */
class WebOfficeBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $atomic = $this->app['config']->get('atomic', []);
        $atomic['weboffice_url'] = rtrim((string) env('ATOMIC_WEBOFFICE_URL', 'http://127.0.0.1:9214'), '/');
        $this->app['config']->set('atomic', $atomic);
    }

    public function boot(): void
    {
        Route::middleware([
            'api',
            'users.service.token.auth',
            'ensure.company.active',
            'ensure.tenant.db.ready',
            'subscription.write.guard',
        ])->prefix('api/v1')->group(function (): void {
            Route::any('/weboffice/{path?}', [WebOfficeBridgeController::class, 'proxy'])->where('path', '.*');
        });
    }
}
