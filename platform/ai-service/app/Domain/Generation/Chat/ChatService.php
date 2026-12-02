<?php

namespace App\Domain\Generation\Chat;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\SessionService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 对话框的唯一入口。
 *
 * 用户说一句话，这里决定它变成什么：直接改（走 ModifyService）、一份待确认的方案
 * （走 ProposalService）、一段回答、还是一句反问。桌面上已经摆着一份待定方案时，
 * 新说的话默认是在对方案提意见 —— 除非他明显在说别的事。
 */
class ChatService
{
    /** 「同意」类口头表达：有待定方案时说这些就等于点了按钮 */
    private const ACCEPT_WORDS = ['同意', '可以', '就这样', '就这么办', '开始吧', '执行吧', '没问题', '好的开始', 'ok', 'OK', '行'];

    private const REJECT_WORDS = ['算了', '不要了', '先不改', '取消', '放弃', '不用了'];

    public function __construct(
        private readonly IntentRouter $router,
        private readonly ModifyService $modify,
        private readonly ProposalService $proposals,
        private readonly BlueprintRepository $blueprints,
        private readonly SessionService $sessions,
        private readonly DeepSeekClient $client,
    ) {}

    /**
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>  kind: edit | proposal | question | clarify | accepted | rejected
     */
    public function chat(AiGenSession $session, string $text, array $selection, ?int $userId): array
    {
        if (! $session->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        $pending = $this->proposals->pending($session);

        if ($pending !== null) {
            return $this->chatWithPendingProposal($session, $pending, $text, $selection, $userId);
        }

        $current = $this->blueprints->latest($session);
        [$catalog, $flowCatalog] = $this->modify->catalogs($session);
        $context = $this->modify->context($session, $current, $text, $selection, $catalog, $flowCatalog);
        $context['selection'] = $selection;

        $intent = $this->router->route($session, $context);

        Log::info('ai.chat.routed', ['session_id' => $session->id, 'intent' => $intent->toArray()]);

        return match ($intent->kind) {
            Intent::QUICK_EDIT => $this->quickEdit($session, $text, $selection, $userId, $intent),
            Intent::PROPOSAL => $this->propose($session, $text, $selection, $userId, $intent),
            Intent::QUESTION => $this->answerQuestion($session, $text, $selection, $context, $intent),
            default => $this->clarify($session, $text, $selection, $intent),
        };
    }

    // ---------- 各分支 ----------

    private function quickEdit(AiGenSession $session, string $text, array $selection, ?int $userId, Intent $intent): array
    {
        $result = $this->modify->modify($session, $text, $selection, $userId);

        return [
            'kind' => $result['needs_clarification'] ? 'clarify' : 'edit',
            'intent' => $intent->toArray(),
            'reply' => $result['reply'],
            'ops' => $result['ops'],
            'notes' => $result['notes'],
            'needs_clarification' => $result['needs_clarification'],
            'resume_stage' => $result['resume_stage'],
            'blueprint_id' => $result['record']?->id,
            'version' => $result['record']?->version,
            'proposal' => null,
        ];
    }

    private function propose(AiGenSession $session, string $text, array $selection, ?int $userId, Intent $intent): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);

        $proposal = $this->proposals->propose($session, $text, $selection, $userId);

        return [
            'kind' => 'proposal',
            'intent' => $intent->toArray(),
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

    private function clarify(AiGenSession $session, string $text, array $selection, Intent $intent): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
        $reply = $intent->reply !== '' ? $intent->reply : '这句话我还不确定要改哪里，能说得具体一点吗？';
        $this->sessions->recordMessage($session, $session->stage, 'system', $reply);

        return [
            'kind' => 'clarify',
            'intent' => $intent->toArray(),
            'reply' => $reply,
            'ops' => [],
            'notes' => [],
            'needs_clarification' => true,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => null,
        ];
    }

    /**
     * 回答关于这套系统的问题。不改任何东西，所以不走 runner 的校验回灌，一次往返就够。
     */
    private function answerQuestion(AiGenSession $session, string $text, array $selection, array $context, Intent $intent): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);

        $reply = '';

        if ($this->client->isConfigured()) {
            try {
                $result = $this->client->chatJson([
                    ['role' => 'system', 'content' => $this->answerSystemPrompt($context)],
                    ['role' => 'user', 'content' => $this->answerUserPrompt($context)],
                ], ['temperature' => 0.3, 'max_tokens' => 1024, 'model' => $this->client->defaultModel()]);

                $this->sessions->addUsage($session, $result->usage, $result->model);
                $reply = trim((string) ($result->json()['reply'] ?? ''));
            } catch (Throwable $e) {
                Log::warning('ai.chat.answer_failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);
            }
        }

        if ($reply === '') {
            $reply = '这个问题我暂时答不上来。你可以点开右边对应的表单或审批流看一下，或者直接告诉我想怎么改。';
        }

        $this->sessions->recordMessage($session, $session->stage, 'system', $reply);

        return [
            'kind' => 'question',
            'intent' => $intent->toArray(),
            'reply' => $reply,
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => null,
        ];
    }

    /**
     * 桌上有待定方案时的对话。
     *
     * 口头的「同意」「算了」直接当按钮；其余一律当成对方案的意见去改进。
     * 不在这里重新跑意图分类：用户看着方案说话，十有八九说的就是方案。
     */
    private function chatWithPendingProposal(AiGenSession $session, AiGenProposal $pending, string $text, array $selection, ?int $userId): array
    {
        $trimmed = trim($text);
        $short = mb_strlen($trimmed) <= 8;

        if ($short && $this->matchesAny($trimmed, self::ACCEPT_WORDS)) {
            $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
            $result = $this->proposals->accept($pending, $userId);

            return $this->acceptedPayload($result);
        }

        if ($short && $this->matchesAny($trimmed, self::REJECT_WORDS)) {
            $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
            $proposal = $this->proposals->reject($pending);

            return [
                'kind' => 'rejected',
                'intent' => ['kind' => 'reject_proposal', 'source' => 'rules'],
                'reply' => '好的，这版方案先放下。想改什么随时说。',
                'ops' => [],
                'notes' => [],
                'needs_clarification' => false,
                'resume_stage' => null,
                'blueprint_id' => null,
                'version' => null,
                'proposal' => $proposal,
            ];
        }

        $proposal = $this->proposals->refine($pending, $text, $userId);

        return [
            'kind' => 'proposal',
            'intent' => ['kind' => 'refine_proposal', 'source' => 'rules'],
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

    /** @param array<string, mixed> $result ProposalService::accept 的返回 */
    public function acceptedPayload(array $result): array
    {
        $failed = $result['rejected'] !== [];

        return [
            'kind' => $failed ? 'accept_failed' : 'accepted',
            'intent' => ['kind' => 'accept_proposal', 'source' => 'rules'],
            'reply' => $result['reply'],
            'ops' => $result['ops'],
            'notes' => $result['notes'],
            'needs_clarification' => false,
            'resume_stage' => $result['resume_stage'],
            'blueprint_id' => $result['record']?->id,
            'version' => $result['record']?->version,
            'proposal' => $result['proposal'],
            'rejected' => $result['rejected'],
        ];
    }

    private function answerSystemPrompt(array $context): string
    {
        $persona = trim((string) ($context['persona'] ?? ''));
        $intro = $persona !== '' ? $persona : '你是一位企业信息化实施顾问。';

        return $intro."\n\n用户正在和你一起搭建一套管理系统，他问了一个问题。根据给你的系统目录和选中对象的定义如实回答，"
            ."不知道就说不知道；不要建议他做没问的改动；用对老板说话的口吻，不出现 key、id 这类技术词。\n"
            .'只输出 JSON：{"reply":"你的回答"}';
    }

    private function answerUserPrompt(array $context): string
    {
        $text = '当前系统：'.($context['app_name'] ?? '')."\n\n栏目树：\n".($context['columns_text'] ?? '');

        if (trim((string) ($context['selection_text'] ?? '')) !== '') {
            $text .= "\n\n用户此刻选中的对象：\n".$context['selection_text'];
        }

        if (trim((string) ($context['selection_detail'] ?? '')) !== '') {
            $text .= "\n\n选中对象的定义：\n".$context['selection_detail'];
        }

        if (trim((string) ($context['history_text'] ?? '')) !== '') {
            $text .= "\n\n最近几轮对话：\n".$context['history_text'];
        }

        return $text."\n\n用户的问题：\n\"\"\"\n".($context['instruction'] ?? '')."\n\"\"\"";
    }

    /** @param array<int, string> $words */
    private function matchesAny(string $text, array $words): bool
    {
        $normalized = rtrim($text, '。！!，,～~ ');

        foreach ($words as $word) {
            if ($normalized === $word || str_starts_with($normalized, $word)) {
                return true;
            }
        }

        return false;
    }
}
