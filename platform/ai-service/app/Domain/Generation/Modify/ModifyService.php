<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Prompt\ModifyPrompt;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;
use App\Models\AiPattern;
use App\Tools\Binding\ToolCatalog;

/**
 * 「选中几个字段，说一句话，AI 改」这条路。
 *
 * 它不是流水线里的一格，而是一条旁路：不改变阶段的线性顺序，只把蓝图改一版，
 * 然后把阶段指针拨回受影响的那一格，让流水线自己往下跑完（关联 → 产物 → 预检）。
 * 这样「改一个字段」和「第一次生成」走的是同一套下游逻辑，不会出现两份行为。
 *
 * 阶段指针拨到哪一格由改动性质决定：
 *  - 新增了表单 → 拨回 fields，因为新表单的字段得让模型生成一次；
 *  - 其余（改字段、改审批、改打印、改目录）→ 拨回 relations，
 *    产物会走确定性重展开，不会再花一次 token 重新选型。
 */
class ModifyService
{
    /** 带进提示词的历史对话条数。再多就只是在烧 token */
    private const HISTORY_LIMIT = 6;

    public function __construct(
        private readonly GenerationRunner $runner,
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly PatternCatalog $patterns,
        private readonly DataFlowCatalog $dataFlows,
        private readonly ToolCatalog $toolCatalog = new ToolCatalog,
    ) {}

    /**
     * 这家企业可挂的 AI 小工具（已发布、企业共享）。模型看的菜单和补丁器校验用的是同一份。
     *
     * @return array<int, array<string, mixed>>
     */
    public function toolsFor(AiGenSession $session): array
    {
        return $this->toolCatalog->forCompany((int) $session->company_id);
    }

    /**
     * @param  array<string, mixed>  $selection  前端选区：{ kind, formKey?, ids[] }
     * @return array{
     *     record: AiGenBlueprint|null,
     *     reply: string,
     *     ops: array<int, array>,
     *     notes: array<int, array>,
     *     needs_clarification: bool,
     *     resume_stage: string|null
     * }
     *
     * @throws GenerationFailedException
     * @throws StageConflictException
     */
    public function modify(
        AiGenSession $session,
        string $instruction,
        array $selection = [],
        ?int $userId = null,
    ): array {
        if (! $session->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        $phase = $session->phaseOrDerived();

        if (! $phase->acceptsModify()) {
            throw StageConflictException::modifyNotAllowed($phase->label());
        }

        $current = $this->blueprints->latest($session);

        [$catalog, $flowCatalog] = $this->catalogs($session);

        $tools = $this->toolsFor($session);
        $prompt = new ModifyPrompt;
        $context = $this->context($session, $current, $instruction, $selection, $catalog, $flowCatalog, $tools);

        // 阶段指针原地不动地抢锁：修改可以在任何相位发生，把 stage 改掉会让
        // 用户刷新页面后看到一个莫名其妙倒退了的进度条
        $entryStage = $session->stage;
        $session = $this->sessions->beginGeneration($session, $entryStage);

        // 先把他说的话记下来，再去跑模型。生成失败时这句话也得留在对话里 ——
        // 否则用户看到的是「我说的话没了，只剩一条报错」
        $this->sessions->recordUserSay($session, $entryStage, $instruction, $selection);

        try {
            $outcome = $this->runner->run(
                $session,
                $entryStage,
                $prompt->system($context),
                $prompt->user($context),
                fn (array $json): array => $this->interpret($current, $json, $catalog, $flowCatalog, $selection, $tools),
                $prompt->options($context),
            );
        } catch (GenerationFailedException $e) {
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        }

        return $this->commit($session, $current, $outcome['value'], $selection, $entryStage, $userId);
    }

    /**
     * 模型看到的菜单和补丁器校验用的目录必须是同一份：菜单里列了
     * risk_notice_card，校验却拿通用目录去查，模型只会被连拒两轮后
     * 退回 standard_document —— 行业版式就这样被绕过去了。
     *
     * @return array{0: PatternCatalog, 1: DataFlowCatalog}
     */
    public function catalogs(AiGenSession $session): array
    {
        return [
            $this->patterns->withExpertTemplates($session->knowledgePack()->printTemplates()),
            $this->dataFlows->withExpertFlows($session->knowledgePack()->dataFlows()),
        ];
    }

    /**
     * 改动类提示词共用的上下文：目录树、选区、选区细节、最近对话、版式菜单、行业知识。
     * 方案流（先分析再出方案）和直接修改看的是同一份材料，差别只在系统提示词。
     *
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    public function context(
        AiGenSession $session,
        Blueprint $current,
        string $instruction,
        array $selection,
        PatternCatalog $catalog,
        DataFlowCatalog $flowCatalog,
        ?array $tools = null,
    ): array {
        return [
            'instruction' => $instruction,
            'ai_tools_text' => ToolCatalog::promptText($tools ?? $this->toolsFor($session)),
            'app_name' => $current->appName(),
            'columns_text' => $this->columnsText($current),
            'selection_text' => $this->selectionText($current, $selection),
            'selection_detail' => $this->selectionDetail($current, $selection),
            'history_text' => $this->historyText($session),
            'field_types' => FieldTypeVocabulary::promptReference(),
            'approval_menu' => $catalog->menuFor(AiPattern::KIND_APPROVAL_FLOW),
            'print_menu' => $catalog->menuFor(AiPattern::KIND_PRINT_TEMPLATE),
            'data_flow_menu' => $flowCatalog->menu(),
            'persona' => $session->expert?->persona,
            'knowledge_text' => $this->knowledgeText($session, $current, $selection),
        ];
    }

    /**
     * 把一份已经试应用过的操作集落成蓝图版本。
     *
     * 直接修改和「同意方案」都走这里：版本怎么存、阶段指针拨到哪、消息怎么记，
     * 只能有一份规则。调用方要自己先 beginGeneration 抢到锁。
     *
     * @param  array{reply: string, ops: array<int, array>, needs_clarification: bool, patched: array}  $value
     * @return array<string, mixed>
     */
    public function commit(
        AiGenSession $session,
        Blueprint $current,
        array $value,
        array $selection,
        Stage $entryStage,
        ?int $userId,
    ): array {
        $patched = $value['patched'];
        $phase = $session->phaseOrDerived();

        // 模型选择反问、或者一条都没应用：不产生蓝图版本，会话回到原样
        if ($value['needs_clarification'] || $patched['applied'] === 0) {
            $session->update([
                'stage' => $entryStage->value,
                'status' => SessionStatus::Active->value,
                'phase' => $phase->value,
                'last_error' => null,
            ]);

            $this->sessions->recordMessage($session, $entryStage, 'system', $value['reply']);

            return [
                'record' => null,
                'reply' => $value['reply'],
                'ops' => $value['ops'],
                'notes' => $patched['notes'],
                'needs_clarification' => true,
                'resume_stage' => null,
            ];
        }

        $resume = $this->resumeStageFor($session, $patched);

        // 目录还没确认：这一轮只是把目录改了一版，人还得再看一眼才算数
        $stillOutlining = $resume === null;
        $recordStage = $stillOutlining ? Stage::Outline : $resume;

        // 蓝图存在「被改动的那一格」名下：撤回时阶段指针能跟着一起回去
        $record = $this->blueprints->save($session, $recordStage, $patched['blueprint'], 'ai', $userId);

        // 蓝图版本本身就是这次改动的确认，不需要再等人点一次。
        // 目录是唯一的例外：确认它是用户的动作，不能替他按掉。
        if (! $stillOutlining) {
            $this->blueprints->confirm($record);
        }

        $session->update([
            'stage' => $recordStage->value,
            'status' => SessionStatus::Active->value,
            'phase' => match (true) {
                // 已发布的系统保持已发布：改完要同步租户库，不是重新走一遍发布
                $phase->isPublished() => SessionPhase::Published->value,
                $stillOutlining => SessionPhase::Clarified->value,
                default => SessionPhase::Generating->value,
            },
            'last_error' => null,
        ]);

        $message = $this->sessions->recordMessage($session, $recordStage, 'system', $value['reply']);
        $message->update([
            'blueprint_id' => $record->id,
            'selection_json' => $selection === [] ? null : $selection,
            'ops_json' => $value['ops'],
        ]);

        return [
            'record' => $record,
            'reply' => $value['reply'],
            'ops' => $value['ops'],
            'notes' => $patched['notes'],
            'needs_clarification' => false,
            'resume_stage' => $resume?->value,
        ];
    }

    /**
     * 改完之后流水线该从哪一格接着跑。
     *
     * 返回 null 表示「哪儿也不跑」—— 目录还没经人确认，下游一个字段都还没有，
     * 这时候把阶段指针推到 relations 只会让流水线撞上「上游未确认」并停在
     * generating 相位上：确认目录的卡片消失了，指令也下不了，用户彻底卡死。
     *
     * 往下游拨的时候也不能只看「有没有新增表单」。字段那一格没有已确认的蓝图
     * 时（目录刚确认、流水线还没开跑），relations 同样无从谈起，必须从 fields
     * 重新来过。
     */
    private function resumeStageFor(AiGenSession $session, array $patched): ?Stage
    {
        if ($this->blueprints->latestConfirmed($session, Stage::Outline) === null) {
            return null;
        }

        if ($patched['effects']['forms_added'] !== []) {
            return Stage::Fields;
        }

        return $this->blueprints->latestConfirmed($session, Stage::Fields) === null
            ? Stage::Fields
            : Stage::Relations;
    }

    /**
     * @return array{value: array|null, validation: ValidationResult}
     */
    /**
     * 把模型吐出的操作集校验并试应用；公开给方案流复用（方案被同意时走同一条校验与落地路径）。
     *
     * @param  array<string, mixed>  $selection
     * @return array{value: array|null, validation: ValidationResult}
     */
    public function interpret(Blueprint $current, array $json, PatternCatalog $catalog, DataFlowCatalog $flowCatalog, array $selection = [], array $tools = []): array
    {
        $validation = ModifyOps::validateShape($json);

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        $ops = $json['ops'];
        $needsClarification = (bool) ($json['needs_clarification'] ?? false);
        $reply = trim((string) ($json['reply'] ?? ''));

        if ($needsClarification || $ops === []) {
            return [
                'value' => [
                    'reply' => $reply !== '' ? $reply : '这条要求我还不确定要改哪里，能说得更具体一点吗？',
                    'ops' => [],
                    'needs_clarification' => true,
                    'patched' => [
                        'blueprint' => $current,
                        'notes' => [],
                        'applied' => 0,
                        'effects' => ['forms_added' => [], 'forms_changed' => [], 'flows_patched' => [], 'columns_changed' => false],
                    ],
                ],
                'validation' => $validation,
            ];
        }

        $patched = (new BlueprintPatcher($catalog, $flowCatalog, $tools))->apply($current, $ops, $selection);

        // 有操作被拒就把拒绝原因回灌给模型，让它在同一轮里改对
        if (! $patched['validation']->passed()) {
            return ['value' => null, 'validation' => $validation->merge($patched['validation'])];
        }

        return [
            'value' => [
                'reply' => $reply !== '' ? $reply : '已按你的要求调整。',
                'ops' => array_values($ops),
                'needs_clarification' => false,
                'patched' => $patched,
            ],
            'validation' => $validation,
        ];
    }

    // ---------- 上下文装配 ----------

    private function columnsText(Blueprint $blueprint): string
    {
        $children = [];

        foreach ($blueprint->columns() as $column) {
            $children[(string) ($column['parent_key'] ?? '')][] = $column;
        }

        $lines = [];

        foreach ($children[''] ?? [] as $top) {
            $key = (string) ($top['key'] ?? '');
            $lines[] = '- '.$key.'：'.($top['name'] ?? '').' ['.($top['node_type'] ?? '').']';

            foreach ($children[$key] ?? [] as $child) {
                $lines[] = '  - '.($child['key'] ?? '').'：'.($child['name'] ?? '').' ['.($child['node_type'] ?? '').']';
            }
        }

        return $lines === [] ? '（还没有栏目）' : implode("\n", $lines);
    }

    /** 选区的一句话描述 */
    private function selectionText(Blueprint $blueprint, array $selection): string
    {
        $kind = (string) ($selection['kind'] ?? '');
        $ids = array_map('strval', is_array($selection['ids'] ?? null) ? $selection['ids'] : []);
        $formKey = (string) ($selection['formKey'] ?? '');
        $flowCode = (string) ($selection['flowCode'] ?? '');

        if ($kind === 'data_flow') {
            return $this->dataFlowSelectionText($blueprint, $flowCode, $ids);
        }

        if ($kind === '' || ($ids === [] && $formKey === '')) {
            return '';
        }

        $formName = $formKey !== ''
            ? (string) ($blueprint->findColumn($formKey)['name'] ?? $formKey)
            : '';

        return match ($kind) {
            'field' => '表单「'.$formName.'」（'.$formKey.'）里的这些字段：'
                .implode('、', $this->fieldLabels($blueprint, $formKey, $ids)),
            'flow_node' => '表单「'.$formName.'」（'.$formKey.'）审批流里的节点：'
                .implode('、', $this->nodeLabels($blueprint, $formKey, $ids)),
            'column' => '栏目：'.implode('、', array_map(
                fn (string $key): string => (string) ($blueprint->findColumn($key)['name'] ?? $key).'（'.$key.'）',
                $ids,
            )),
            'print' => '表单「'.$formName.'」（'.$formKey.'）的打印模板',
            default => '',
        };
    }

    /**
     * 选中一条数据流（或它画布上的某几个节点）时的描述。
     *
     * 节点本身改不了 —— 版式把节点链定死了，能动的只有数据源、槽位和调度。
     * 但用户点的是某个节点，说的是「这个分组不对」，所以要把他点的那几个节点的
     * 配置摊开给模型看，它才知道该怎么换参数重生成整条流。
     *
     * @param  array<int, string>  $nodeIds
     */
    private function dataFlowSelectionText(Blueprint $blueprint, string $flowCode, array $nodeIds): string
    {
        foreach ($blueprint->dataFlows() as $flow) {
            if ((string) ($flow['pattern_code'] ?? '') !== $flowCode) {
                continue;
            }

            $selected = array_flip($nodeIds);
            $lines = [
                '数据流「'.($flow['name'] ?? $flowCode).'」（flowCode='.$flowCode.'）'
                .'，数据源表单「'.($flow['form_name'] ?? '').'」（'.($flow['__columnKey'] ?? '').'）'
                .'，调度 '.($flow['schedule'] ?? '').'。节点：',
            ];

            foreach ($flow['data']['nodes'] ?? [] as $node) {
                $id = (string) ($node['client_id'] ?? '');
                $lines[] = '  - '.$id.' | '.($node['type'] ?? '').'「'.($node['name'] ?? '').'」：'
                    .json_encode($node['config'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    .(isset($selected[$id]) ? '   ← 用户选中了这个' : '');
            }

            $slots = [];

            foreach ($flow['slots'] ?? [] as $slot => $spec) {
                $slots[] = $slot.'→'.($spec['code'] ?? '').'（'.($spec['label'] ?? '').'）';
            }

            if ($slots !== []) {
                $lines[] = '  当前槽位映射：'.implode('、', $slots);
            }

            return implode("\n", $lines);
        }

        return '';
    }

    /**
     * 行业蓝本里与选中表单相关的那一片。
     *
     * 只给这一张表单的字段基线与建议选型。整份知识包有几十万字，全塞进来不仅
     * 超上下文，还会诱导模型「顺手把蓝本里有而这张表没有的都补上」—— 那不是
     * 用户要的修改，是一次没人同意的重生成。
     */
    private function knowledgeText(AiGenSession $session, Blueprint $blueprint, array $selection): string
    {
        $pack = $session->knowledgePack();
        $formKey = (string) ($selection['formKey'] ?? '');

        if ($pack->isEmpty() || $formKey === '') {
            return '';
        }

        $column = $blueprint->findColumn($formKey);
        $fields = $pack->baselineFields($formKey, (string) ($column['name'] ?? ''));

        if ($fields === []) {
            return '';
        }

        $lines = ['这张表单的字段基线（蓝本要求至少有这些，可以多不能少）：'];

        foreach ($fields as $field) {
            $lines[] = '  - '.($field['label'] ?? '').'（'.($field['code'] ?? '').'，'.($field['type'] ?? '').'）';
        }

        return implode("\n", $lines);
    }

    /**
     * 选区所在对象的完整定义。
     *
     * 给的是整张表单的字段清单而不是只给选中的那几个：模型要判断「这个字段该改成
     * 什么类型」「新字段插在哪」，必须看到上下文。但也只给这一张表单 —— 整套系统
     * 的字段一起塞进去，几十张表单能轻松吃掉几万 token。
     */
    private function selectionDetail(Blueprint $blueprint, array $selection): string
    {
        $formKey = (string) ($selection['formKey'] ?? '');

        // 选中的是栏目：表单给字段清单，分组给「分组 + 子栏目 + 各表单字段摘要」。
        // 不给这些，模型只知道一个 key，连该表有没有人员字段都不知道
        if ($formKey === '' && (string) ($selection['kind'] ?? '') === 'column') {
            return $this->columnSelectionDetail($blueprint, $selection);
        }

        if ($formKey === '') {
            return '';
        }

        return $this->formDetail($blueprint, $formKey, $selection);
    }

    private function columnSelectionDetail(Blueprint $blueprint, array $selection): string
    {
        $ids = array_map('strval', is_array($selection['ids'] ?? null) ? $selection['ids'] : []);
        $blocks = [];

        foreach ($ids as $key) {
            $column = $blueprint->findColumn($key);

            if ($column === null) {
                continue;
            }

            if ($blueprint->isFormColumn($key)) {
                $blocks[] = $this->formDetail($blueprint, $key, []);

                continue;
            }

            if (($column['node_type'] ?? '') !== 'group') {
                $blocks[] = '栏目「'.($column['name'] ?? $key).'」（'.$key.'，'.($column['node_type'] ?? '').'）是页面，没有字段。';

                continue;
            }

            $lines = ['分组「'.($column['name'] ?? $key).'」（'.$key.'）下的栏目：'];

            foreach ($blueprint->columns() as $child) {
                if (($child['parent_key'] ?? null) !== $key) {
                    continue;
                }

                $childKey = (string) ($child['key'] ?? '');
                $line = '  - '.$childKey.'：'.($child['name'] ?? '').' ['.($child['node_type'] ?? '').']';

                if ($blueprint->isFormColumn($childKey)) {
                    $labels = array_slice(array_map(
                        static fn (array $f): string => (string) ($f['label'] ?? ''),
                        array_filter($blueprint->fields($childKey), static fn (array $f): bool => ($f['parentId'] ?? null) === null),
                    ), 0, 12);
                    $line .= $labels === [] ? '（还没有字段）' : ' 字段：'.implode('、', $labels);
                }

                $lines[] = $line;
            }

            if (count($lines) === 1) {
                $lines[] = '  （空分组）';
            }

            $blocks[] = implode("\n", $lines);
        }

        return implode("\n\n", $blocks);
    }

    private function formDetail(Blueprint $blueprint, string $formKey, array $selection): string
    {
        $column = $blueprint->findColumn($formKey);

        if ($column === null) {
            return '';
        }

        $ids = array_flip(array_map('strval', is_array($selection['ids'] ?? null) ? $selection['ids'] : []));
        $lines = ['表单「'.($column['name'] ?? $formKey).'」（'.$formKey.'，'.($column['node_type'] ?? '').'）的字段：'];
        $byId = array_column($blueprint->fields($formKey), null, 'id');

        foreach ($blueprint->fields($formKey) as $field) {
            $id = (string) ($field['id'] ?? '');
            $line = '  - '.$id.' | code='.($field['code'] ?? '').' | '.($field['label'] ?? '')
                .' | type='.($field['type'] ?? '')
                .(($field['required'] ?? false) ? ' | 必填' : '');

            $parentId = $field['parentId'] ?? null;

            if ($parentId !== null) {
                $line .= ' | 属于子表 '.($byId[$parentId]['label'] ?? '?');
            }

            $options = $field['specialSettings']['options'] ?? null;

            if (is_array($options) && $options !== []) {
                $line .= ' | 选项：'.implode('/', array_column($options, 'label'));
            }

            if (isset($ids[$id])) {
                $line .= '   ← 用户选中了这个';
            }

            $lines[] = $line;
        }

        $flowText = $this->flowText($blueprint, $formKey, $ids);

        if ($flowText !== '') {
            $lines[] = '';
            $lines[] = $flowText;
        }

        return implode("\n", $lines);
    }

    /** @param array<string, int> $selectedIds */
    private function flowText(Blueprint $blueprint, string $formKey, array $selectedIds): string
    {
        foreach ($blueprint->approvalFlows() as $flow) {
            if ((string) ($flow['__columnKey'] ?? '') !== $formKey) {
                continue;
            }

            $lines = [
                '该表单的审批流（骨架 '.($flow['pattern_code'] ?? '').'）节点：',
            ];

            $this->walkNodes($flow['flow']['nodes'] ?? [], $selectedIds, $lines, '  ');

            return implode("\n", $lines);
        }

        return '';
    }

    /**
     * @param  array<int, array>  $nodes
     * @param  array<string, int>  $selectedIds
     * @param  array<int, string>  $lines
     */
    private function walkNodes(array $nodes, array $selectedIds, array &$lines, string $indent): void
    {
        foreach ($nodes as $node) {
            $id = (string) ($node['id'] ?? '');
            $type = (string) ($node['type'] ?? '');

            if ($type === 'condition') {
                $lines[] = $indent.'- '.$id.' | 条件分支「'.($node['name'] ?? '').'」';

                foreach ($node['branches'] ?? [] as $branch) {
                    $lines[] = $indent.'  · 分支「'.($branch['name'] ?? '').'」'
                        .(($branch['isDefault'] ?? false) ? '（兜底）' : '');
                    $this->walkNodes($branch['children'] ?? [], $selectedIds, $lines, $indent.'    ');
                }

                continue;
            }

            $approver = $node['approver'] ?? [];
            $mode = (string) ($approver['mode'] ?? '');
            $who = match ($mode) {
                'deptLeader' => '第 '.($approver['deptLeaderLevel'] ?? 1).' 级主管',
                'memberField' => '人员字段「'.($approver['memberFieldLabel'] ?? '').'」',
                'initiator' => '发起人',
                default => $mode,
            };

            $lines[] = $indent.'- '.$id.' | 审批「'.($node['name'] ?? '').'」| 审批人：'.$who
                .(isset($selectedIds[$id]) ? '   ← 用户选中了这个' : '');
        }
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<int, string>
     */
    private function fieldLabels(Blueprint $blueprint, string $formKey, array $ids): array
    {
        $byId = array_column($blueprint->fields($formKey), null, 'id');

        return array_map(
            static fn (string $id): string => '「'.($byId[$id]['label'] ?? $id).'」（'.$id.'）',
            $ids,
        );
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<int, string>
     */
    private function nodeLabels(Blueprint $blueprint, string $formKey, array $ids): array
    {
        $names = [];

        foreach ($blueprint->approvalFlows() as $flow) {
            if ((string) ($flow['__columnKey'] ?? '') !== $formKey) {
                continue;
            }

            $flat = [];
            $this->flattenNodes($flow['flow']['nodes'] ?? [], $flat);

            foreach ($ids as $id) {
                $names[] = '「'.($flat[$id]['name'] ?? $id).'」（'.$id.'）';
            }
        }

        return $names === [] ? $ids : $names;
    }

    /**
     * @param  array<int, array>  $nodes
     * @param  array<string, array>  $flat
     */
    private function flattenNodes(array $nodes, array &$flat): void
    {
        foreach ($nodes as $node) {
            $flat[(string) ($node['id'] ?? '')] = $node;

            foreach ($node['branches'] ?? [] as $branch) {
                $this->flattenNodes($branch['children'] ?? [], $flat);
            }
        }
    }

    /**
     * 最近几轮的对话。
     *
     * 只取 is_conversation 的那些：assistant 里是模型吐的原始 JSON，role=user
     * 里还混着几千字的阶段提示词，塞回提示词除了浪费 token 还会诱导它去复制
     * 上一轮的操作集。
     */
    private function historyText(AiGenSession $session): string
    {
        $messages = $session->messages()
            ->where('is_conversation', true)
            ->orderByDesc('id')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->reverse();

        $lines = [];

        foreach ($messages as $message) {
            $content = trim((string) $message->content);

            if ($content === '') {
                continue;
            }

            $lines[] = ($message->role === 'user' ? '用户：' : 'AI：').$content;
        }

        return implode("\n", $lines);
    }
}
