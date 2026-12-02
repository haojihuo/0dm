<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\AiBridgeController;
use App\Http\Middleware\HideAiManagedSystemApps;
use App\Http\Middleware\InjectAiToolsMenu;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * AI 微服务接入（overlay 新增文件，不改上游任何已有文件；唯一的一处改动是 bootstrap/providers.php 多一行注册本类）。
 *
 * 做两件事：
 *  1. 注册 /api/v1/ai-generator/* 透传路由 → ai-service /api/v1/ai/*（鉴权、企业上下文、套餐守卫复用网关既有中间件别名）。
 *  2. 给 api 路由组追加一个响应过滤中间件：把 AI 托管的系统从「CUBE 系统设置」的可搭建列表里隐藏，
 *     AI 生成的系统只在「AI 系统设置」里管理；运行态（/system-apps/accessible、菜单）不受影响。
 *
 * 配置全部来自 .env（不入库、不改 config/*.php）：
 *   ATOMIC_AI_URL=http://127.0.0.1:9213
 *   AI_INTERNAL_TOKEN=<与 ai-service 一致>
 *   AI_HIDE_MANAGED_FROM_CUBE=true
 *   AI_TOOLS_MENU_INJECT=true            （左侧栏「AI 小工具」菜单，InjectAiToolsMenu）
 */
class AiBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // config/atomic.php 是上游文件，不改它；这里把 AI 的三项补进 config 树
        $atomic = $this->app['config']->get('atomic', []);
        $atomic['ai_url'] = rtrim((string) env('ATOMIC_AI_URL', 'http://127.0.0.1:9213'), '/');
        $atomic['ai_internal_token'] = (string) env('AI_INTERNAL_TOKEN', '');
        $atomic['ai_hide_managed'] = filter_var(env('AI_HIDE_MANAGED_FROM_CUBE', true), FILTER_VALIDATE_BOOL);
        // 左侧栏「AI 小工具」菜单（views/ai-tools），默认开；关掉只是不出菜单，/ai-tools 路由与 /ai-generator/tools* 接口仍在
        $atomic['ai_tools_menu_inject'] = filter_var(env('AI_TOOLS_MENU_INJECT', true), FILTER_VALIDATE_BOOL);
        $this->app['config']->set('atomic', $atomic);

        // WebOffice 微服务（/api/v1/weboffice/* 透传）顺带在这里注册，providers.php 不再加锚点
        $this->app->register(WebOfficeBridgeServiceProvider::class);
        // 问卷微服务（/api/v1/survey/* 与 /api/v1/survey-public/* 透传 + 「问卷管理」菜单注入）同上
        $this->app->register(SurveyBridgeServiceProvider::class);
        // 企业侧「套餐中心」（/api/v1/plan-center/overview + 菜单注入）同上
        $this->app->register(PlanCenterBridgeServiceProvider::class);
        // 微信小程序能力桥（/api/v1/mp/*：小程序码 / 订阅消息 / openid 绑定）同上
        $this->app->register(MpBridgeServiceProvider::class);
    }

    public function boot(): void
    {
        $this->registerRoutes();

        if ((bool) config('atomic.ai_hide_managed')) {
            Route::pushMiddlewareToGroup('api', HideAiManagedSystemApps::class);
        }
        if ((bool) config('atomic.ai_tools_menu_inject')) {
            Route::pushMiddlewareToGroup('api', InjectAiToolsMenu::class);
        }
    }

    private function registerRoutes(): void
    {
        // 与上游 routes/api.php 第 179 行那组租户业务路由同一套中间件
        Route::middleware([
            'api',
            'users.service.token.auth',
            'ensure.company.active',
            'ensure.tenant.db.ready',
            'subscription.write.guard',
        ])->prefix('api/v1')->group(function (): void {
            // SSE 三条要边读边回，不能走通配 proxy（它会把响应体整个读完再回）
            Route::post('/ai-generator/sessions/{session}/pipeline/stream', [AiBridgeController::class, 'streamPipeline'])
                ->whereNumber('session');
            Route::get('/ai-generator/sessions/{session}/events/stream', [AiBridgeController::class, 'streamTurnEvents'])
                ->whereNumber('session');
            // AI 问数：POST 带 question 的 SSE
            Route::post('/ai-generator/insight/sessions/{session}/chat/stream', [AiBridgeController::class, 'streamInsightChat'])
                ->whereNumber('session');

            Route::any('/ai-generator/{path?}', [AiBridgeController::class, 'proxy'])->where('path', '.*');
        });
    }
}
