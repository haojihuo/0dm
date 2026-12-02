<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\SurveyBridgeController;
use App\Http\Middleware\InjectSurveyMenu;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 问卷微服务（survey-service，127.0.0.1:9215）接入 5174 网关（overlay 新增文件）。
 * 由 AiBridgeServiceProvider::register() 顺带 $this->app->register()，providers.php 不加新锚点。
 *
 *  1. /api/v1/survey/*          管理接口 + 需登录填写：走网关既有鉴权中间件，带企业 / 用户上下文透传。
 *  2. /api/v1/survey-public/*   公开填写（匿名问卷）：不鉴权，只透传真实 IP / UA / 设备号，网关侧限流。
 *  3. /api/v1/users/menu        响应里追加一级菜单「问卷管理」（我的问卷 / 模板中心）。
 *
 * 配置来自 .env（不入库、不改 config/*.php）：
 *   ATOMIC_SURVEY_URL=http://127.0.0.1:9215
 *   SURVEY_MENU_INJECT=true
 */
class SurveyBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $atomic = $this->app['config']->get('atomic', []);
        $atomic['survey_url'] = rtrim((string) env('ATOMIC_SURVEY_URL', 'http://127.0.0.1:9215'), '/');
        $atomic['survey_menu_inject'] = filter_var(env('SURVEY_MENU_INJECT', true), FILTER_VALIDATE_BOOL);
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
            Route::any('/survey/{path?}', [SurveyBridgeController::class, 'proxy'])->where('path', '.*');
        });

        // 公开填写：与上游 /auth/login 等公开路由同一个 api 组，不鉴权；按 IP 限流兜底（服务端还有一层）
        Route::middleware(['api', 'throttle:120,1'])->prefix('api/v1')->group(function (): void {
            Route::any('/survey-public/{path?}', [SurveyBridgeController::class, 'proxyPublic'])->where('path', '.*');
        });

        if ((bool) config('atomic.survey_menu_inject')) {
            Route::pushMiddlewareToGroup('api', InjectSurveyMenu::class);
        }
    }
}
