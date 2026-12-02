<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\HardsysBridgeController;
use App\Http\Middleware\InjectHardsysMenu;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 写死系统（hardsys）接入 5174 网关（overlay 新增文件，不改上游任何已有文件；
 * 唯一的改动是 bootstrap/providers.php 多一行注册本类，由 patch-upstream.mjs 插入）。
 *
 *  1. /api/v1/hardsys/* 透传到控制面（127.0.0.1:9301），带企业 / 用户上下文与桥接口令。
 *  2. /api/v1/users/menu 响应里追加「写死系统」一级菜单与「基础设置 → 写死系统设置」。
 *
 * 配置来自 .env（不入库、不改 config/*.php）：
 *   ATOMIC_HARDSYS_URL=http://127.0.0.1:9301
 *   HS_BRIDGE_TOKEN=<与控制面 HS_BRIDGE_TOKEN 一致>
 *   HS_MENU_INJECT=true
 *
 * 运行入口不经网关：浏览器直接访问同源 /hs/{slug}/，由 nginx auth_request 问控制面放行。
 */
class HardsysBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $atomic = $this->app['config']->get('atomic', []);
        $atomic['hardsys_url'] = rtrim((string) env('ATOMIC_HARDSYS_URL', 'http://127.0.0.1:9301'), '/');
        $atomic['hardsys_bridge_token'] = (string) env('HS_BRIDGE_TOKEN', '');
        $atomic['hardsys_menu_inject'] = filter_var(env('HS_MENU_INJECT', true), FILTER_VALIDATE_BOOL);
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
            Route::any('/hardsys/{path?}', [HardsysBridgeController::class, 'proxy'])->where('path', '.*');
        });

        if ((bool) config('atomic.hardsys_menu_inject')) {
            Route::pushMiddlewareToGroup('api', InjectHardsysMenu::class);
        }
    }
}
