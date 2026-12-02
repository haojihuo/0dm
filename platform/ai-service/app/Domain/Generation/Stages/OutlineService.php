<?php

namespace App\Domain\Generation\Stages;

use App\Domain\Expert\KnowledgePack;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\ColumnTreeNormalizer;
use App\Domain\Generation\Contract\StageContracts;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\BlueprintValidationException;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Prompt\PromptLibrary;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;

/**
 * 阶段 3：应用名 + 栏目树。
 *
 * 这是人工介入价值最高的一步 —— 树的形状定了，后面几十张表单的字段都照它生成，
 * 在这里改一个节点比在导入后改一张表单便宜得多。所以生成完一定停下来等确认。
 */
class OutlineService
{
    /** 平台 system_apps.name 上限 50 */
    private const MAX_APP_NAME = 50;

    /**
     * 有专家时的栏目软上限。
     *
     * 一套完整的安全生产管理大约 60 张表单，ERP 更多。定在 150 是「再多就不像
     * 一套系统而像把整个公司塞进一个应用」的分界线，而且只提示不拦。
     */
    private const SOFT_MAX_COLUMNS_WITH_EXPERT = 150;

    public function __construct(
        private readonly GenerationRunner $runner,
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly PromptLibrary $prompts,
    ) {}

    /**
     * @throws GenerationFailedException
     * @throws StageConflictException
     */
    public function generate(AiGenSession $session): AiGenBlueprint
    {
        $this->sessions->assertStageReady($session, Stage::Outline);

        $current = $this->blueprints->latest($session);
        $selected = $current->selectedModuleKeys();

        $pack = $session->knowledgePack();

        if (! $pack->isEmpty() && $selected !== []) {
            return $this->generateByModule($session, $current, $pack);
        }

        $session = $this->sessions->beginGeneration($session, Stage::Outline);

        $prompt = $this->prompts->build(Stage::Outline, [
            'intent' => (string) $session->intent_text,
            'domain' => (string) ($current->domain() ?? 'other'),
            'app_name' => $current->appName(),
            'modules_text' => $this->modulesText($current),
            'answers_text' => $this->answersText($current),
        ]);

        try {
            $outcome = $this->runner->run(
                $session,
                Stage::Outline,
                $prompt['system'],
                $prompt['user'],
                fn (array $json): array => $this->interpret($json, $selected),
                // 有回合在跑时：thinking 与目录 JSON 都逐字直播
                $prompt['options'] + ['json_key' => 'outline', 'json_label' => $current->appName()],
            );
        } catch (GenerationFailedException $e) {
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        }

        // 重新生成会换掉整棵树，挂在旧 key 上的表单字段全部失效
        $blueprint = $this->blueprints->latest($session)
            ->withMerge($outcome['value'])
            ->with('forms', [])
            ->with('outline_notes', $outcome['validation']->toArray()['issues']);

        return $this->sessions->completeGeneration($session, Stage::Outline, $blueprint, $session->user_id);
    }

    /**
     * 有专家时：一个模块一次调用，并发跑完再拼成一棵树。
     *
     * 关键不在快，在深。让模型一次铺完二十个模块，它会自己给自己省事 ——
     * 每个模块收敛成一张表，看着像一套系统，用起来什么都记不下。一次只给它
     * 一个模块，注意力集中在这一块上，「安全生产责任制」才会自然展开成
     * 责任书、考核记录、履职台账几张表。
     *
     * @throws GenerationFailedException
     */
    private function generateByModule(AiGenSession $session, Blueprint $current, KnowledgePack $pack): AiGenBlueprint
    {
        $targets = $this->moduleTargets($current, $pack);

        if ($targets === []) {
            throw StageConflictException::nothingToGenerate(Stage::Outline);
        }

        $session = $this->sessions->beginGeneration($session, Stage::Outline);

        $persona = $session->expert?->persona;
        $answers = $this->answersText($current);

        try {
            $requests = [];

            foreach ($targets as $key => $target) {
                $prompt = $this->prompts->build(Stage::Outline, [
                    'variant' => 'module',
                    'persona' => $persona,
                    'intent' => (string) $session->intent_text,
                    'app_name' => $current->appName(),
                    'module_key' => $key,
                    'module_name' => $target['name'],
                    'module_purpose' => $target['purpose'],
                    'baseline_text' => $target['baseline'],
                    'sibling_modules_text' => $this->siblingModulesText($targets, $key),
                    'answers_text' => $answers,
                ]);

                $requests[$key] = [
                    'system' => $prompt['system'],
                    'user' => $prompt['user'],
                    'options' => $prompt['options'],
                ];
            }

            $batch = $this->runner->runBatch(
                $session,
                Stage::Outline,
                $requests,
                fn (string $key, array $json): array => $this->interpretModule($key, $json),
                [
                    // 有回合在跑时一模块一条流并行直播：thinking 按模块分组，JSON 逐字打印
                    'stream' => true,
                    'json_key' => true,
                    'labels' => array_map(static fn (array $t): string => $t['name'], $targets),
                ],
            );
        } catch (StageConflictException $e) {
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        }

        $merged = [];
        $failures = [];

        foreach ($batch['results'] as $key => $result) {
            if ($result instanceof GenerationFailedException) {
                $failures[$key] = $result->getMessage();

                continue;
            }

            array_push($merged, ...$result['value']);
        }

        // 一个模块都没铺出来才算阶段失败。铺出来一部分就先给用户看：
        // 少两个模块可以让专家补齐，整棵树没了就只能从头再来
        if ($merged === []) {
            $reason = '所有模块的栏目生成都失败了：'.implode('；', array_slice($failures, 0, 3));
            $this->sessions->failGeneration($session, $reason);

            throw GenerationFailedException::validation(
                Stage::Outline,
                (new ValidationResult)->add(ValidationIssue::error('outline.all_modules_failed', $reason, 'columns')),
                null,
                $batch['usage'],
            );
        }

        $normalized = (new ColumnTreeNormalizer)->normalize(
            $merged,
            $current->selectedModuleKeys(),
            self::SOFT_MAX_COLUMNS_WITH_EXPERT,
        );

        $validation = (new ValidationResult)->addNotes($normalized['notes']);

        foreach ($failures as $key => $message) {
            $validation->add(ValidationIssue::warning(
                'outline.module_failed',
                "模块「{$key}」的栏目没能生成（{$message}），可以在确认前手工补上，或让专家重跑一次。",
                'columns',
            ));
        }

        $blueprint = $this->blueprints->latest($session)
            ->with('columns', $normalized['columns'])
            ->with('forms', [])
            ->with('outline_notes', $validation->toArray()['issues']);

        return $this->sessions->completeGeneration($session, Stage::Outline, $blueprint, $session->user_id);
    }

    /**
     * 要铺哪些模块，以及每个模块的蓝本。
     *
     * 以用户在澄清阶段勾选的为准，知识包只提供蓝本。勾了但蓝本里没有的照样铺，
     * 只是没有基线表单清单 —— 客户提的行业特例本来就不在蓝本里。
     *
     * @return array<string, array{name: string, purpose: string, baseline: string, form_names: array<int, string>}>
     */
    private function moduleTargets(Blueprint $current, KnowledgePack $pack): array
    {
        $selected = array_flip($current->selectedModuleKeys());
        $targets = [];

        foreach ($current->modules() as $module) {
            $key = (string) ($module['key'] ?? '');

            if ($key === '' || ! isset($selected[$key])) {
                continue;
            }

            $packModule = $pack->module($key);

            $targets[$key] = [
                'name' => (string) ($module['name'] ?? $packModule['name'] ?? $key),
                'purpose' => (string) ($module['description'] ?? $packModule['purpose'] ?? ''),
                'baseline' => $packModule === null ? '' : $this->baselineText($pack, $packModule),
                'form_names' => $packModule === null ? [] : $this->formNames($pack, $packModule),
            ];
        }

        return $targets;
    }

    /**
     * @param  array<string, mixed>  $packModule
     * @return array<int, string>
     */
    private function formNames(KnowledgePack $pack, array $packModule): array
    {
        $names = [];

        foreach ($pack->moduleForms($packModule) as $form) {
            $name = trim((string) ($form['name'] ?? ''));

            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** @param array<string, mixed> $packModule */
    private function baselineText(KnowledgePack $pack, array $packModule): string
    {
        $lines = [];

        foreach ($pack->moduleForms($packModule) as $form) {
            $type = ($form['node_type'] ?? 'form') === 'flow_form' ? 'flow_form（带审批）' : 'form';
            $purpose = trim((string) ($form['purpose'] ?? ''));

            $lines[] = sprintf(
                '- %s（%s）%s',
                $form['name'] ?? $form['key'] ?? '',
                $type,
                $purpose !== '' ? '：'.$purpose : '',
            );
        }

        return implode("\n", $lines);
    }

    /**
     * 别的模块已经有哪些表单。
     *
     * 模块是并发跑的，各自看不见对方的产出，于是「仓库档案」会同时出现在
     * 组织模块和基础资料模块里 —— 两轮调用都觉得自己该管仓库。光给模块名
     * 不够，得把表单名摊开，模型才知道这张表已经有人建了。
     *
     * 自己要排除掉：本模块的清单已经在 baseline_text 里，再出现一次只会让
     * 模型以为那是「别人的表单」而躲开不建。
     *
     * @param  array<string, array{name: string, purpose: string, baseline: string, form_names: array<int, string>}>  $targets
     */
    private function siblingModulesText(array $targets, string $excludeKey): string
    {
        $lines = [];

        foreach ($targets as $key => $target) {
            if ($key === $excludeKey) {
                continue;
            }

            $lines[] = '- '.$target['name'].'（'.$key.'）';

            foreach ($target['form_names'] as $name) {
                $lines[] = '    · '.$name;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * 单个模块的输出。这里不跑 ColumnTreeNormalizer —— 它要看到整棵树才能判断
     * 父子关系、重名与空分组，逐模块跑等于每次都拿着残缺的树下结论。
     *
     * @return array{value: array<int, array>|null, validation: ValidationResult}
     */
    private function interpretModule(string $moduleKey, array $json): array
    {
        $validation = StageContracts::validateShape(Stage::Outline, $json);

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        $columns = [];
        $forms = 0;

        foreach ($json['columns'] as $column) {
            if (! is_array($column)) {
                continue;
            }

            $nodeType = strtolower(trim((string) ($column['node_type'] ?? $column['nodeType'] ?? 'form')));

            if ($nodeType !== ColumnTreeNormalizer::NODE_GROUP) {
                $forms++;
                // 模型偶尔漏填 module，漏了这棵树就过不了覆盖度校验。
                // 这一轮本来就只在铺这个模块，直接补上比回灌一轮便宜
                $column['module'] = $moduleKey;
            }

            $columns[] = $column;
        }

        if ($forms === 0) {
            $validation->add(ValidationIssue::error(
                'outline.module_has_no_form',
                "模块「{$moduleKey}」一张表单都没有。",
                'columns',
                '至少给出一个 node_type=form 或 flow_form 的栏目，并把 module 字段填成 '.$moduleKey.'。',
            ));
        }

        return ['value' => $columns, 'validation' => $validation];
    }

    /**
     * 人工编辑整棵树后提交。
     *
     * 传全量而不是增量：树的编辑往往是「删两个、挪一个、改三个名字」，
     * 增量协议要表达这些反而更容易对不上。
     *
     * @param  array<int, array>  $columns
     *
     * @throws BlueprintValidationException
     * @throws StageConflictException
     */
    public function updateColumns(
        AiGenSession $session,
        array $columns,
        ?string $appName = null,
        bool $confirm = false,
        ?int $userId = null,
    ): AiGenBlueprint {
        if ($session->stage !== Stage::Outline) {
            throw StageConflictException::wrongStage($session->stage, Stage::Outline);
        }

        $current = $this->blueprints->latest($session);

        $normalized = (new ColumnTreeNormalizer)->normalize(
            $columns,
            $current->selectedModuleKeys(),
            // 手工编辑时的上限要和生成时一致，否则用户一保存就多出一条「栏目偏多」
            $session->hasExpert() ? self::SOFT_MAX_COLUMNS_WITH_EXPERT : ColumnTreeNormalizer::DEFAULT_SOFT_MAX_COLUMNS,
        );
        $validation = (new ValidationResult)->addNotes($normalized['notes']);

        if (! $validation->passed()) {
            throw BlueprintValidationException::of($validation);
        }

        $blueprint = $current->with('columns', $normalized['columns']);

        if ($appName !== null) {
            $trimmed = trim($appName);

            if ($trimmed === '') {
                throw BlueprintValidationException::of(
                    (new ValidationResult)->add(ValidationIssue::error('outline.app_name_empty', '应用名不能为空。', 'app.name'))
                );
            }

            $blueprint = $blueprint->with('app.name', mb_substr($trimmed, 0, self::MAX_APP_NAME));
        }

        // 改过树就必须重跑字段：旧 forms 是按旧 key 生成的
        $blueprint = $blueprint
            ->with('forms', [])
            ->with('outline_notes', $validation->toArray()['issues']);

        $record = $this->blueprints->save($session, Stage::Outline, $blueprint, 'human', $userId);

        if ($confirm) {
            $this->sessions->confirmStage($session, $userId);
        }

        return $record;
    }

    // ---------- 模型输出解释 ----------

    /**
     * @param  array<int, string>  $selectedModuleKeys
     * @return array{value: array|null, validation: ValidationResult}
     */
    private function interpret(array $json, array $selectedModuleKeys): array
    {
        $validation = StageContracts::validateShape(Stage::Outline, $json);

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        $normalized = (new ColumnTreeNormalizer)->normalize($json['columns'], $selectedModuleKeys);
        $validation->addNotes($normalized['notes']);

        $appName = trim((string) data_get($json, 'app.name', ''));

        $value = ['columns' => $normalized['columns']];

        // 模型这一轮可能给出更贴切的应用名；给了就用，没给就保留澄清阶段的
        if ($appName !== '') {
            $value['app'] = ['name' => mb_substr($appName, 0, self::MAX_APP_NAME)];
        }

        return ['value' => $value, 'validation' => $validation];
    }

    // ---------- 提示词上下文 ----------

    private function modulesText(Blueprint $blueprint): string
    {
        $selected = array_flip($blueprint->selectedModuleKeys());
        $lines = [];

        foreach ($blueprint->modules() as $module) {
            $key = (string) ($module['key'] ?? '');

            if (! isset($selected[$key])) {
                continue;
            }

            $line = '- '.$key.'：'.(string) ($module['name'] ?? '');

            $description = trim((string) ($module['description'] ?? ''));
            if ($description !== '') {
                $line .= '（'.$description.'）';
            }

            $tags = [];
            if ($module['needsApproval'] ?? false) {
                $tags[] = '需要审批';
            }
            if ($module['needsPrint'] ?? false) {
                $tags[] = '需要打印';
            }
            if ($tags !== []) {
                $line .= ' ['.implode('，', $tags).']';
            }

            $lines[] = $line;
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
