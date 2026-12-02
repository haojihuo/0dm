<?php

namespace App\Jobs;

use App\Billing\UsageContext;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stages\OutlineService;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Generation\Turn\TurnNarrator;
use App\Domain\Generation\Turn\TurnStream;
use App\Models\AiGenSession;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 在后台规划目录，过程通过回合事件流直播：状态行、每个模块的 thinking 与 JSON 逐字。
 */
class RunOutlineJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(
        public readonly int $sessionId,
        public readonly ?int $userId,
    ) {}

    public function handle(OutlineService $outline): void
    {
        $session = AiGenSession::query()->find($this->sessionId);

        if ($session === null) {
            return;
        }
        UsageContext::current()->set((int) $session->company_id, (int) $session->user_id, UsageContext::SCENE_GENERATE, 'gen_session', (int) $session->id);

        $turn = TurnStream::resume($session) ?? TurnStream::begin($session, 'outline', ['label' => '规划目录']);

        try {
            TurnContext::run($turn, function (TurnStream $turn) use ($session, $outline): void {
                $turn->thinking(TurnNarrator::requirementsClear());
                self::planOutline($turn, $session, $outline);
                $turn->finish(['result' => 'outline']);
            });
        } catch (Throwable $e) {
            Log::warning('ai.outline.job_failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);
            self::releaseSession($session, $e);
        }
    }

    /**
     * 「正在规划目录 → 模型流 → 目录规划完成 → 一句话 + 卡片」。
     *
     * 需求复核明确之后接着跑目录的那条路径（RunClarifyJob）也走这里，两边文案一致。
     */
    public static function planOutline(TurnStream $turn, AiGenSession $session, OutlineService $outline): void
    {
        $turn->status('outline', TurnNarrator::PLANNING_OUTLINE);

        $record = $outline->generate($session->refresh());

        $blueprint = app(BlueprintRepository::class)->latest($session->refresh());
        $forms = count($blueprint->formColumns());

        $turn->statusDone('outline', TurnNarrator::OUTLINE_PLANNED.($forms > 0 ? "（{$forms} 张表单）" : ''));
        $turn->say(TurnNarrator::OUTLINE_READY, ['card' => 'outline', 'version' => $record->version]);
        $turn->card('outline', ['version' => $record->version, 'forms' => $forms]);
    }

    /** 任务挂了别让会话卡在「生成中」：阶段服务多半已经 failGeneration 了，这里兜底 */
    public static function releaseSession(AiGenSession $session, Throwable $e): void
    {
        $session->refresh();

        if ($session->status === SessionStatus::Generating) {
            $session->update([
                'status' => SessionStatus::Failed->value,
                'last_error' => mb_substr($e->getMessage(), 0, 2000),
            ]);
        }
    }

    public function failed(?Throwable $e): void
    {
        $session = AiGenSession::query()->find($this->sessionId);

        if ($session === null) {
            return;
        }

        $turn = TurnStream::resume($session);
        $turn?->fail($e?->getMessage() ?? '后台任务异常退出');
        self::releaseSession($session, $e ?? new \RuntimeException('后台任务异常退出'));
    }
}
