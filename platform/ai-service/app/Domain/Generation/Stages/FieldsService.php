<?php

namespace App\Domain\Generation\Stages;

use App\Domain\Expert\KnowledgePack;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\FieldCodeGenerator;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\Contract\StageContracts;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\BlueprintValidationException;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Domain\Generation\Prompt\PromptLibrary;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnContext;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;

/**
 * 阶段 4：逐表单并发生成 fieldSchema。
 *
 * 一张表单一次调用。单张失败不拖累整批：失败的表单落一条 error 记在蓝图里，
 * 用户可以只重跑那一张，而不是把几十张表单的 token 重烧一遍。
 */
class FieldsService
{
    /** 少于这个数基本是模型敷衍了事 */
    private const MIN_FIELDS = 4;

    private const SOFT_MAX_FIELDS = 40;

    public function __construct(
        private readonly GenerationRunner $runner,
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly PromptLibrary $prompts,
    ) {}

    /**
     * 生成字段。
     *
     * @param  array<int, string>  $onlyColumnKeys  只重跑这几张表单；空数组表示全量
     *
     * @throws GenerationFailedException
     * @throws StageConflictException
     */
    public function generate(AiGenSession $session, array $onlyColumnKeys = []): AiGenBlueprint
    {
        $this->sessions->assertStageReady($session, Stage::Fields);

        $current = $this->blueprints->latest($session);
        $targets = $this->resolveTargets($current, $onlyColumnKeys);

        if ($targets === []) {
            throw StageConflictException::nothingToGenerate(Stage::Fields);
        }

        $pack = $session->knowledgePack();
        $session = $this->sessions->beginGeneration($session, Stage::Fields);

        // 每张表单一出结果就落到工作蓝图、记一笔进度、往回合里推一条 item_done：
        // 用户看着右边的目录树一张张打勾，而不是对着进度条等十分钟
        $working = $current;
        $workingFailures = (array) $current->get('field_failures', []);
        $turn = TurnContext::current();
        $labels = [];

        foreach ($targets as $key => $column) {
            $labels[$key] = (string) ($column['name'] ?? $key);
        }

        $onItem = function (string $key, mixed $outcome) use (&$working, &$workingFailures, $session, $labels, $turn): void {
            $ok = ! $outcome instanceof GenerationFailedException;

            if ($ok) {
                $forms = $working->forms();
                $forms[$key] = $outcome['value'];
                unset($workingFailures[$key]);
                $working = $working->with('forms', $forms)->with('field_failures', $workingFailures);
                $this->blueprints->saveWorking($session, $working);
            }

            PipelineProgress::itemDone($session, Stage::Fields, $key, $labels[$key] ?? $key, $ok, ['kind' => 'form']);
            $turn?->itemDone(Stage::Fields, $key, ['name' => $labels[$key] ?? $key, 'ok' => $ok, 'kind' => 'form']);
        };

        try {
            $requests = [];

            foreach ($targets as $key => $column) {
                $prompt = $this->prompts->build(Stage::Fields, [
                    'app_name' => $current->appName(),
                    'form_name' => (string) ($column['name'] ?? ''),
                    'purpose' => (string) ($column['purpose'] ?? ''),
                    'node_type' => (string) ($column['node_type'] ?? 'form'),
                    'siblings_text' => $this->siblingsText($current, $key),
                    'answers_text' => $this->answersText($current),
                    'baseline_fields_text' => $this->baselineFieldsText($pack, $key, (string) ($column['name'] ?? '')),
                ]);

                $requests[$key] = [
                    'system' => $prompt['system'],
                    'user' => $prompt['user'],
                    'options' => $prompt['options'],
                ];
            }

            $batch = $this->runner->runBatch(
                $session,
                Stage::Fields,
                $requests,
                fn (string $key, array $json): array => $this->interpret($key, $json, $targets[$key]),
                ['on_item' => $onItem, 'labels' => $labels],
            );
        } catch (StageConflictException $e) {
            // 预算闸门在批次开始前就可能拦下来，别把会话留在 generating 状态
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        }

        $forms = $current->forms();
        $failures = [];

        foreach ($batch['results'] as $key => $result) {
            if ($result instanceof GenerationFailedException) {
                $failures[$key] = $result->getMessage();
                // 失败的表单不留半成品，否则用户以为生成成功了
                unset($forms[$key]);

                continue;
            }

            $forms[$key] = $result['value'];
        }

        $blueprint = $current
            ->with('forms', $forms)
            ->with('field_failures', $failures);

        // 第四批：按表单名关键词自动挂 AI 小工具（知识包生成结果默认携带工具）
        try {
            $auto = app(\App\Tools\Binding\ToolAutoBinder::class)->apply(
                $blueprint,
                (int) $session->company_id,
                (int) ($session->user_id ?? 0),
            );
            $blueprint = $auto['blueprint'];
            if ($auto['bound'] > 0) {
                $blueprint = $blueprint->with('ai_tool_auto_bind', [
                    'bound' => $auto['bound'],
                    'ensured' => $auto['ensured'],
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ai_tool.auto_bind_failed', ['session' => $session->id, 'error' => $e->getMessage()]);
        }

        $record = $this->sessions->completeGeneration($session, Stage::Fields, $blueprint, $session->user_id);

        // 全部失败说明不是偶发问题（多半是 Key 失效或限流），当成阶段失败让用户看到
        if ($failures !== [] && count($failures) === count($targets)) {
            $this->sessions->failGeneration($session, '所有表单的字段生成都失败了：'.implode('；', $failures));
        }

        return $record;
    }

    /**
     * 人工编辑一张表单的字段。
     *
     * @param  array<int, array>  $fields  可含 children 的字段树，与模型输出同构
     *
     * @throws BlueprintValidationException
     * @throws StageConflictException
     */
    public function updateForm(
        AiGenSession $session,
        string $columnKey,
        array $fields,
        ?string $title = null,
        bool $confirm = false,
        ?int $userId = null,
    ): AiGenBlueprint {
        if ($session->stage !== Stage::Fields) {
            throw StageConflictException::wrongStage($session->stage, Stage::Fields);
        }

        $current = $this->blueprints->latest($session);
        $column = $current->findColumn($columnKey);

        if (! $current->isFormColumn($columnKey)) {
            throw BlueprintValidationException::of(
                (new ValidationResult)->add(ValidationIssue::error(
                    'fields.unknown_form',
                    "栏目 {$columnKey} 不是一张表单。",
                    'columns',
                ))
            );
        }

        $interpreted = $this->interpret($columnKey, ['title' => $title ?? ($column['name'] ?? ''), 'fields' => $fields], $column);

        if (! $interpreted['validation']->passed()) {
            throw BlueprintValidationException::of($interpreted['validation']);
        }

        $forms = $current->forms();
        $forms[$columnKey] = $interpreted['value'];

        $failures = $current->get('field_failures', []);
        unset($failures[$columnKey]);

        $blueprint = $current->with('forms', $forms)->with('field_failures', $failures);

        $record = $this->blueprints->save($session, Stage::Fields, $blueprint, 'human', $userId);

        if ($confirm) {
            $this->confirm($session, $userId);
        }

        return $record;
    }

    /**
     * 确认字段阶段。所有表单都得有字段才能往下走 —— 空表单导进去就是个废节点。
     *
     * @throws StageConflictException
     */
    public function confirm(AiGenSession $session, ?int $userId = null): AiGenSession
    {
        $blueprint = $this->blueprints->latest($session);
        $missing = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($blueprint->fields($key) === []) {
                $missing[] = (string) ($column['name'] ?? $key);
            }
        }

        if ($missing !== []) {
            throw StageConflictException::formsWithoutFields($missing);
        }

        return $this->sessions->confirmStage($session, $userId);
    }

    // ---------- 内部 ----------

    /**
     * @return array<string, array> columnKey => column
     */
    private function resolveTargets(Blueprint $blueprint, array $onlyColumnKeys): array
    {
        $wanted = $onlyColumnKeys === [] ? null : array_flip(array_map('strval', $onlyColumnKeys));
        $targets = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($key === '') {
                continue;
            }

            if ($wanted !== null && ! isset($wanted[$key])) {
                continue;
            }

            $targets[$key] = $column;
        }

        return $targets;
    }

    /**
     * @return array{value: array|null, validation: ValidationResult}
     */
    private function interpret(string $columnKey, array $json, array $column): array
    {
        $validation = StageContracts::validateShape(Stage::Fields, $json);

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        $normalized = (new FieldNormalizer)->normalize($json['fields'], new FieldCodeGenerator);
        $fields = $normalized['fields'];

        $validation->addNotes(array_map(
            static fn (array $note): array => $note + ['path' => 'forms.'.$columnKey],
            $normalized['notes'],
        ));

        $dataBearing = array_filter($fields, static fn (array $f): bool => FieldTypeVocabulary::isDataBearing((string) $f['type']));

        if (count($dataBearing) < self::MIN_FIELDS) {
            $validation->add(ValidationIssue::error(
                'fields.too_few',
                '表单「'.($column['name'] ?? $columnKey).'」只有 '.count($dataBearing).' 个可录入字段，不足以支撑业务。',
                'forms.'.$columnKey,
                '给出 8~25 个字段，涵盖该业务对象的标识、分类、金额/数量、责任人、时间与备注。',
            ));
        }

        if (count($fields) > self::SOFT_MAX_FIELDS) {
            $validation->add(ValidationIssue::warning(
                'fields.too_many',
                '表单「'.($column['name'] ?? $columnKey).'」有 '.count($fields).' 个字段，录入负担偏重，可在确认前删减。',
                'forms.'.$columnKey,
            ));
        }

        $title = trim((string) ($json['title'] ?? '')) ?: (string) ($column['name'] ?? $columnKey);

        return [
            'value' => FormDocumentFactory::make($title, $fields),
            'validation' => $validation,
        ];
    }

    /**
     * 知识包里这张表单的字段基线。
     *
     * 栏目 key 是生成时新造的，和知识包里的 key 对不上，所以 KnowledgePack
     * 先按 key 找、找不到再按表单名匹配。匹配不上就给空串，这张表单按通用方式生成。
     */
    private function baselineFieldsText(KnowledgePack $pack, string $columnKey, string $formName): string
    {
        $fields = $pack->baselineFields($columnKey, $formName);

        if ($fields === []) {
            return '';
        }

        $lines = [];

        foreach ($fields as $field) {
            $options = is_array($field['options'] ?? null) ? $field['options'] : [];

            $lines[] = sprintf(
                '- %s（code=%s，type=%s%s）%s',
                $field['label'] ?? $field['code'] ?? '',
                $field['code'] ?? '',
                $field['type'] ?? 'input_text',
                ($field['required'] ?? false) ? '，必填' : '',
                $options === [] ? '' : '，选项：'.implode('/', $options),
            );
        }

        return implode("\n", $lines);
    }

    /** 让模型知道还有哪些表单存在，它才能正确地用 select_data 指过去 */
    private function siblingsText(Blueprint $blueprint, string $selfKey): string
    {
        $lines = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($key === '' || $key === $selfKey) {
                continue;
            }

            $lines[] = '- '.$key.'：'.(string) ($column['name'] ?? '');
        }

        return implode("\n", $lines);
    }

    private function answersText(Blueprint $blueprint): string
    {
        $lines = [];

        foreach (ClarifyService::answerDigest($blueprint) as $item) {
            $lines[] = '- '.$item['question'].' → '.implode('、', $item['answer']);
        }

        return implode("\n", $lines);
    }
}
