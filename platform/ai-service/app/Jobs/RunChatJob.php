<?php

namespace App\Jobs;

use App\Billing\UsageContext;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Generation\Turn\TurnNarrator;
use App\Domain\Generation\Turn\TurnStream;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 工作台里的一句对话，在后台跑：
 *
 *  - chat：   意图判断（模型 thinking 流）→ 直接改 / 出方案 / 回答 / 反问
 *  - answer： 用户点选了方案里的问题答案 → 带着答案重出一版方案
 *  - refine： 用户对方案提了意见 → 改进方案
 *
 * 过程写进回合事件流；改完需要接着跑流水线的话（新增了表单等），这里直接把流水线
 * 拉起来 —— 浏览器刷新也不会丢这一步。
 */
class RunChatJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const ACTION_CHAT = 'chat';

    public const ACTION_ANSWER = 'answer';

    public const ACTION_REFINE = 'refine';

    public int $timeout = 900;

    public int $tries = 1;

    /**
     * @param  array<string, mixed>  $selection
     * @param  array<string, string>  $answers
     */
    public function __construct(
        public readonly int $sessionId,
        public readonly ?int $userId,
        public readonly string $action,
        public readonly string $text = '',
        public readonly array $selection = [],
        public readonly ?int $proposalId = null,
        public readonly array $answers = [],
    ) {}

    public function handle(ChatService $chat, ProposalService $proposals, PipelineService $pipeline): void
    {
        $session = AiGenSession::query()->find($this->sessionId);

        if ($session === null) {
            return;
        }
        UsageContext::current()->set((int) $session->company_id, (int) ($this->userId ?? $session->user_id), UsageContext::SCENE_CHAT, 'gen_session', (int) $session->id);

        $turn = TurnStream::resume($session) ?? TurnStream::begin($session, 'chat', ['label' => '正在理解您的要求']);

        try {
            $result = TurnContext::run($turn, fn (TurnStream $turn): array => $this->run($turn, $session, $chat, $proposals));
        } catch (Throwable $e) {
            Log::warning('ai.chat.job_failed', [
                'session_id' => $session->id,
                'action' => $this->action,
                'error' => $e->getMessage(),
            ]);
            // 回合已由 TurnContext::run 标成失败；这里只把会话状态放出来
            RunOutlineJob::releaseSession($session, $e);

            return;
        }

        // 改动牵出了后续阶段（例如新加了一张表单要生成字段）：对话回合已经收口，
        // 直接把流水线拉起来。浏览器看到会话上挂着流水线回合就会接着订阅。
        if (! empty($result['resume_stage'])) {
            try {
                $pipeline->start($session->refresh(), $this->userId);
            } catch (Throwable $e) {
                Log::warning('ai.chat.resume_pipeline_failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * @return array<string, mixed>  ChatService 那一套返回
     */
    private function run(TurnStream $turn, AiGenSession $session, ChatService $chat, ProposalService $proposals): array
    {
        $result = match ($this->action) {
            self::ACTION_ANSWER => $this->answer($turn, $session, $proposals),
            self::ACTION_REFINE => $this->refine($turn, $session, $proposals),
            default => $this->chat($turn, $session, $chat),
        };

        $kind = (string) ($result['kind'] ?? '');

        $turn->statusDone('chat', TurnNarrator::chatDoneStatus($kind));
        $turn->card('chat', ['kind' => $kind, 'proposal_id' => $result['proposal'] instanceof AiGenProposal ? $result['proposal']->id : null]);
        $turn->finish([
            'result' => 'chat',
            'kind' => $kind,
            'needs_clarification' => (bool) ($result['needs_clarification'] ?? false),
            'resume_stage' => $result['resume_stage'] ?? null,
            'blueprint_id' => $result['blueprint_id'] ?? null,
            'version' => $result['version'] ?? null,
            'rejected' => array_values(array_map(
                static fn ($r): string => is_array($r) ? (string) ($r['message'] ?? '') : (string) $r,
                is_array($result['rejected'] ?? null) ? $result['rejected'] : [],
            )),
        ]);

        return $result;
    }

    private function chat(TurnStream $turn, AiGenSession $session, ChatService $chat): array
    {
        $turn->thinking(TurnNarrator::chatReceived($this->text));
        $turn->status('chat', TurnNarrator::ANALYZING_INSTRUCTION);

        return $chat->chat($session, $this->text, $this->selection, $this->userId);
    }

    private function answer(TurnStream $turn, AiGenSession $session, ProposalService $proposals): array
    {
        $target = $this->proposal($session);

        $turn->thinking(TurnNarrator::proposalAnswered(count($this->answers)));
        $turn->status('chat', '正在按您的选择调整方案');

        $next = $proposals->answer($target, $this->answers, $this->userId);

        return $this->proposalPayload($next, 'answer_proposal');
    }

    private function refine(TurnStream $turn, AiGenSession $session, ProposalService $proposals): array
    {
        $target = $this->proposal($session);

        $turn->thinking(TurnNarrator::proposalRefined($this->text));
        $turn->status('chat', '正在按您的意见改进方案');

        $next = $proposals->refine($target, $this->text, $this->userId);

        return $this->proposalPayload($next, 'refine_proposal');
    }

    private function proposal(AiGenSession $session): AiGenProposal
    {
        $proposal = AiGenProposal::query()->where('session_id', $session->id)->find((int) $this->proposalId);

        if ($proposal === null) {
            throw new \RuntimeException('方案不存在或已被处理。');
        }

        return $proposal;
    }

    /** @return array<string, mixed> */
    private function proposalPayload(AiGenProposal $proposal, string $intent): array
    {
        return [
            'kind' => 'proposal',
            'intent' => ['kind' => $intent, 'source' => 'rules'],
            'reply' => (string) ($proposal->analysis_json['analysis'] ?? ''),
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => $proposal,
        ];
    }

    public function failed(?Throwable $e): void
    {
        $session = AiGenSession::query()->find($this->sessionId);

        if ($session === null) {
            return;
        }

        TurnStream::resume($session)?->fail($e?->getMessage() ?? '后台任务异常退出');
        RunOutlineJob::releaseSession($session, $e ?? new \RuntimeException('后台任务异常退出'));
    }
}
