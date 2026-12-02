<?php

namespace App\Providers;

use App\Billing\Points;
use App\Billing\UsageContext;
use App\Billing\UsageRecorder;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(UsageContext::class, fn (): UsageContext => new UsageContext);
        $this->app->singleton(Points::class, fn (): Points => Points::fromConfig());

        $this->app->singleton(DeepSeekClient::class, function (): DeepSeekClient {
            $client = new DeepSeekClient(config('deepseek'));
            // 每次模型调用落一行账（谁的、哪个场景由 UsageContext 决定；没有企业上下文就不记）
            $client->onUsage(fn (ChatResult $result) => $this->app->make(UsageRecorder::class)->record($result));

            return $client;
        });
        // 小工具看图用的客户端（主供应商是 DeepSeek 时借智谱 glm-4.6v），见 config/tools.php 的 vision 段
        $this->app->singleton(\App\Tools\Runtime\VisionProvider::class, fn (): \App\Tools\Runtime\VisionProvider => new \App\Tools\Runtime\VisionProvider($this->app));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 队列 worker 是常驻进程：每个任务开跑前清掉上一任务留下的记账上下文，由任务自己重新设置
        Queue::before(fn () => $this->app->make(UsageContext::class)->clear());
        Queue::after(fn () => $this->app->make(UsageContext::class)->clear());
    }
}
