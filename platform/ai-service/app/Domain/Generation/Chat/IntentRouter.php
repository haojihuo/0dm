<?php

namespace App\Domain\Generation\Chat;

use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Prompt\IntentPrompt;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Turn\TurnContext;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\DeepSeek\ThinkingSplitter;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 一句话进来，先分流：直接改、先出方案、回答问题、还是反问。
 *
 * 模型分类是主路；模型挂了或者答非所问时退到规则。规则故意写得保守 ——
 * 它只负责在「明显是小改动」时放行，其余一律送去出方案。宁可多让用户点一次同意，
 * 也不替他瞎猜着改系统。
 */
class IntentRouter
{
    /** 直接改动的动词。句子短、带这些词、还选中了对象，大概率是精确小改 */
    private const EDIT_VERBS = [
        '必填', '选填', '非必填', '改成', '改为', '换成', '重命名', '改名', '叫做',
        '删掉', '删除', '去掉', '移到', '放到', '挪到', '排到', '提前', '放前面', '放后面',
        '隐藏', '显示', '加一个字段', '加个字段', '增加字段', '新增字段', '默认值', '小数', '单位',
    ];

    /** 结构性 / 业务性的信号词。出现就该先出方案 */
    private const DESIGN_SIGNALS = [
        '模块', '栏目', '板块', '流程', '体系', '一套', '管起来', '管理起来', '完善', '补充', '梳理',
        '我们企业', '我们公司', '我们厂', '我们这边', '实际情况', '业务', '角色', '岗位', '人员',
        '负责人', '控制人', '管理员', '按金额', '分级', '多级', '联动', '关联', '对接', '不符合', '不太对',
    ];

    private const QUESTION_SIGNALS = ['吗？', '吗?', '什么意思', '是干嘛', '干什么用', '怎么用', '为什么', '是不是', '有几', '多少', '能不能', '会不会', '是什么', '哪里看', '怎么看'];

    public function __construct(
        private readonly DeepSeekClient $client,
        private readonly SessionService $sessions,
    ) {}

    /**
     * @param  array{instruction: string, selection: array<string, mixed>, selection_text: string, columns_text: string, history_text: string}  $context
     */
    public function route(AiGenSession $session, array $context): Intent
    {
        $fallback = $this->byRules($context);

        // 规则已经很有把握的情况（选中了具体对象 + 短句小改）就别再花一次往返
        if ($fallback->confidence >= 0.9) {
            return $fallback;
        }

        if (! $this->client->isConfigured()) {
            return $fallback;
        }

        $prompt = new IntentPrompt;
        $messages = [
            ['role' => 'system', 'content' => $prompt->system()],
            ['role' => 'user', 'content' => $prompt->user($context)],
        ];
        $options = $prompt->options() + ['model' => $this->client->defaultModel()];
        unset($options['max_repair_rounds']);

        try {
            $result = $this->classify($messages, $options);

            $this->sessions->addUsage($session, $result->usage, $result->model);

            $json = GenerationRunner::withoutThinking($result->json());
        } catch (DeepSeekException|Throwable $e) {
            Log::warning('ai.chat.intent_fallback', ['session_id' => $session->id, 'error' => $e->getMessage()]);

            return $fallback;
        }

        $kind = (string) ($json['intent'] ?? '');

        if (! in_array($kind, Intent::ALL, true)) {
            return $fallback;
        }

        $reply = trim((string) ($json['reply'] ?? ''));

        if ($kind === Intent::CLARIFY && $reply === '') {
            $reply = $fallback->reply !== '' ? $fallback->reply : '这句话我还不确定要改哪里，能说得具体一点吗？比如是哪张表单、哪个字段。';
        }

        return new Intent(
            $kind,
            max(0.0, min(1.0, (float) ($json['confidence'] ?? 0.7))),
            trim((string) ($json['reason'] ?? '')),
            $reply,
            'model',
        );
    }

    /**
     * 跑一次分类。对话在后台回合里时用流式：模型开头那句 thinking 一个字一个字
     * 推给浏览器，用户看得见「我在想什么」；没有回合（老向导 / sync）就一次拿回。
     *
     * @param  array<int, array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $options
     *
     * @throws DeepSeekException
     */
    private function classify(array $messages, array $options): ChatResult
    {
        $turn = TurnContext::current();

        if ($turn === null) {
            return $this->client->chatJson($messages, $options);
        }

        $splitter = new ThinkingSplitter(
            static fn (string $text) => $turn->thinkingDelta($text, 'intent', '判断意图'),
            static fn (string $text) => null,
        );

        try {
            $result = $this->client->stream(
                $messages,
                static fn (string $delta) => $splitter->push($delta),
                $options + ['json' => true, 'on_tick' => GenerationRunner::tickHandler($turn)],
            );
            $turn->hint(null);

            return $result;
        } finally {
            $splitter->finish();
            $turn->flush();
        }
    }

    /**
     * 规则兜底。公开出来是为了可测 —— 模型那条路在单测里不会真的跑。
     *
     * @param  array{instruction: string, selection: array<string, mixed>}  $context
     */
    public function byRules(array $context): Intent
    {
        $text = trim((string) ($context['instruction'] ?? ''));
        $selection = is_array($context['selection'] ?? null) ? $context['selection'] : [];
        $kind = (string) ($selection['kind'] ?? '');
        $hasSelection = $kind !== '';
        $precise = in_array($kind, ['field', 'flow_node', 'flow_branch', 'print'], true);
        $length = mb_strlen($text);

        if ($this->containsAny($text, self::QUESTION_SIGNALS) || str_ends_with($text, '？') || str_ends_with($text, '?')) {
            // 「能不能加个字段？」是请求不是提问 —— 带编辑动词的问句当请求处理
            if (! $this->containsAny($text, self::EDIT_VERBS)) {
                return new Intent(Intent::QUESTION, 0.75, '句子是在提问', '', 'rules');
            }
        }

        if ($length <= 6 && ! $hasSelection) {
            return new Intent(Intent::CLARIFY, 0.8, '太短且没有选中对象', '你想改哪里？可以先在右边点一下要改的表单或字段，再告诉我怎么改。', 'rules');
        }

        $hasEditVerb = $this->containsAny($text, self::EDIT_VERBS);
        $hasDesignSignal = $this->containsAny($text, self::DESIGN_SIGNALS);

        if ($precise && $hasEditVerb && $length <= 40 && ! $hasDesignSignal) {
            return new Intent(Intent::QUICK_EDIT, 0.92, '选中了具体对象且是短句小改', '', 'rules');
        }

        if ($precise && $length <= 40 && ! $hasDesignSignal) {
            return new Intent(Intent::QUICK_EDIT, 0.7, '选中了具体对象', '', 'rules');
        }

        if ($hasEditVerb && $length <= 30 && ! $hasDesignSignal) {
            return new Intent(Intent::QUICK_EDIT, 0.6, '短句带明确的改动动词', '', 'rules');
        }

        return new Intent(Intent::PROPOSAL, $hasDesignSignal ? 0.8 : 0.55, $hasDesignSignal ? '含业务/结构性信号' : '范围不明，先出方案稳妥', '', 'rules');
    }

    /** @param array<int, string> $needles */
    private function containsAny(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }
}
