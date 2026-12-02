<?php

use App\Http\Middleware\AuthenticateWithUsersServiceToken;
use App\Http\Middleware\EnforceCompanySubscriptionWriteGuard;
use App\Http\Middleware\EnsureCompanyActive;
use App\Http\Middleware\EnsureTenantDatabaseReady;
use App\Http\Middleware\MockDesignerAuth;
use App\Http\Middleware\ResolveCompanyContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(\App\Http\Middleware\SetLocaleFromAcceptLanguage::class);
        // 注册租户分库中间件别名，便于在 routes/api.php 按路由组精确挂载。
        $middleware->alias([
            'resolve.company.context' => ResolveCompanyContext::class,
            'ensure.tenant.db.ready' => EnsureTenantDatabaseReady::class,
            'mock.designer.auth' => MockDesignerAuth::class,
            'users.service.token.auth' => AuthenticateWithUsersServiceToken::class,
            'subscription.write.guard' => EnforceCompanySubscriptionWriteGuard::class,
            'ensure.company.active' => EnsureCompanyActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
