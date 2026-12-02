<?php

namespace App\Domain\Generation\Stages;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;

/**
 * 阶段 5：解析跨表单关联。
 *
 * 这一步刻意不调模型。字段阶段已经让模型写下了「这个字段指向哪张表单」的意图，
 * 而 mappingRules 两端要的都是字段 id —— 蓝图里所有表单的字段 id 此刻都已存在，
 * 是一道纯查表的活。再问一遍模型只会引入新的幻觉，还要多烧一轮 token。
 *
 * 唯一无法在这里定下来的是 sourceSystemId / sourceColumnId / sourceDefinitionId：
 * 它们是导入建出栏目和表单定义之后才存在的自增 ID，所以保留 __targetFormKey
 * 让导入器做第二趟回填。
 */
class RelationsService
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
    ) {}

    /**
     * @throws StageConflictException
     */
    public function resolve(AiGenSession $session, ?int $userId = null): AiGenBlueprint
    {
        $this->sessions->assertStageReady($session, Stage::Relations);

        // 虽然不调模型，也走一遍 begin/complete：状态机统一，还能挡住重复点击
        $session = $this->sessions->beginGeneration($session, Stage::Relations);

        $current = $this->blueprints->latest($session);
        $validation = new ValidationResult;

        $forms = $current->forms();
        $relations = [];

        foreach ($current->formColumns() as $column) {
            $columnKey = (string) ($column['key'] ?? '');
            $fields = $current->fields($columnKey);

            if ($fields === []) {
                continue;
            }

            $changed = false;

            foreach ($fields as $index => $field) {
                if (($field['type'] ?? '') !== 'select_data') {
                    continue;
                }

                $outcome = $this->resolveField($current, $columnKey, $field, $index, $validation);

                $fields[$index] = $outcome['field'];
                $changed = true;

                if ($outcome['relation'] !== null) {
                    $relations[] = $outcome['relation'];
                }
            }

            if ($changed) {
                $forms[$columnKey]['fieldSchema'] = array_values($fields);
            }
        }

        $blueprint = $current
            ->with('forms', $forms)
            ->with('relations', $relations)
            ->with('relation_notes', $validation->toArray()['issues']);

        return $this->sessions->completeGeneration($session, Stage::Relations, $blueprint, $userId ?? $session->user_id);
    }

    /**
     * @return array{field: array, relation: array|null}
     */
    private function resolveField(
        Blueprint $blueprint,
        string $columnKey,
        array $field,
        int $index,
        ValidationResult $validation,
    ): array {
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $path = 'forms.'.$columnKey.'.fieldSchema.'.$index;
        $label = (string) ($field['label'] ?? $field['code'] ?? '');

        $wanted = (string) ($settings['__targetFormKey'] ?? '');
        $targetKey = $this->matchTargetColumn($blueprint, $wanted, $label);

        if ($targetKey === null) {
            $validation->add(ValidationIssue::warning(
                'relation.unresolved',
                "关联字段「{$label}」找不到目标表单".($wanted !== '' ? "（{$wanted}）" : '').'，导入后需要手工选择数据源。',
                $path,
            ));

            unset($settings['__targetFormKey'], $settings['__mappingRules']);
            $field['specialSettings'] = $settings;

            return ['field' => $field, 'relation' => null];
        }

        $targetColumn = $blueprint->findColumn($targetKey);
        $targetFields = $blueprint->fields($targetKey);

        // 目标表单还没生成字段：关联留着但内容无从解析
        if ($targetFields === []) {
            $validation->add(ValidationIssue::warning(
                'relation.target_empty',
                "关联字段「{$label}」指向的表单「".($targetColumn['name'] ?? $targetKey).'」还没有字段，关联内容留空。',
                $path,
            ));
        }

        $settings['__targetFormKey'] = $targetKey;
        $settings['sourceFormName'] = (string) ($targetColumn['name'] ?? $targetKey);

        $settings['selectedDisplayFields'] = $this->resolveDisplayFields(
            $settings['selectedDisplayFields'] ?? [],
            $targetFields,
        );
        $settings['displayFieldsText'] = implode("\n", $settings['selectedDisplayFields']);

        $mapping = $this->resolveMappingRules(
            $settings['__mappingRules'] ?? [],
            $targetFields,
            $blueprint->fields($columnKey),
            $label,
            $path,
            $validation,
        );

        $settings['mappingRules'] = $mapping;
        // 配过映射才算「已配置」，前端据此决定要不要提示用户去补
        $settings['processConfigured'] = $mapping !== [];

        unset($settings['__mappingRules']);
        $field['specialSettings'] = $settings;

        return [
            'field' => $field,
            'relation' => [
                'from_form_key' => $columnKey,
                'from_field_code' => (string) ($field['code'] ?? ''),
                'from_field_id' => (string) ($field['id'] ?? ''),
                'to_form_key' => $targetKey,
                'display_fields' => $settings['selectedDisplayFields'],
                'mapping_count' => count($mapping),
            ],
        ];
    }

    /**
     * 目标表单匹配：先认 key，再认名字。
     *
     * 模型写错 key 的情况不少（写成模块 key、写成中文名、少个前缀），但它写的
     * 名字通常是对的，所以退化到按名字匹配比直接放弃有用得多。
     */
    private function matchTargetColumn(Blueprint $blueprint, string $wanted, string $fieldLabel): ?string
    {
        $formColumns = $blueprint->formColumns();

        if ($formColumns === []) {
            return null;
        }

        if ($wanted !== '') {
            foreach ($formColumns as $column) {
                if ((string) ($column['key'] ?? '') === $wanted) {
                    return $wanted;
                }
            }

            // 少写/多写 frm_ 前缀
            $alternatives = [
                'frm_'.$wanted,
                (string) preg_replace('/^frm_/', '', $wanted),
            ];

            foreach ($formColumns as $column) {
                if (in_array((string) ($column['key'] ?? ''), $alternatives, true)) {
                    return (string) $column['key'];
                }
            }

            // 写成了名字或模块 key
            $needle = $this->fold($wanted);

            foreach ($formColumns as $column) {
                if ($this->fold((string) ($column['name'] ?? '')) === $needle
                    || $this->fold((string) ($column['module'] ?? '')) === $needle) {
                    return (string) $column['key'];
                }
            }
        }

        // 最后一招：字段名里包含某张表单的名字，例如「关联客户档案」→ 客户档案
        $labelFolded = $this->fold($fieldLabel);

        if ($labelFolded !== '') {
            $best = null;
            $bestLength = 0;

            foreach ($formColumns as $column) {
                $name = $this->fold((string) ($column['name'] ?? ''));

                if ($name !== '' && mb_strlen($name) > $bestLength && str_contains($labelFolded, $name)) {
                    $best = (string) $column['key'];
                    $bestLength = mb_strlen($name);
                }
            }

            return $best;
        }

        return null;
    }

    /**
     * 选择弹窗里展示的列。设计器按「字段 label」匹配，所以这里要落成目标表单
     * 真实存在的 label；对不上的丢掉，全丢光就取目标表单前两个可录入字段。
     *
     * @param  array<int, array>  $targetFields
     * @return array<int, string>
     */
    private function resolveDisplayFields(mixed $wanted, array $targetFields): array
    {
        $available = [];

        foreach ($targetFields as $field) {
            // 子表单子字段不能当展示列
            if (($field['parentId'] ?? null) !== null) {
                continue;
            }

            if (! FieldTypeVocabulary::isDataBearing((string) ($field['type'] ?? ''))) {
                continue;
            }

            $available[$this->fold((string) ($field['label'] ?? ''))] = (string) ($field['label'] ?? '');
        }

        $resolved = [];

        foreach (is_array($wanted) ? $wanted : [] as $candidate) {
            $folded = $this->fold((string) $candidate);

            if (isset($available[$folded]) && ! in_array($available[$folded], $resolved, true)) {
                $resolved[] = $available[$folded];
            }
        }

        if ($resolved === []) {
            $resolved = array_slice(array_values($available), 0, 2);
        }

        return $resolved;
    }

    /**
     * 把语义映射翻译成设计器的 mappingRules。
     *
     * sourceFieldId 是目标表单里的字段 id，targetFieldId 是本表单里的字段 id ——
     * 两端都是 id 而不是 code，这是最容易写错的地方。
     *
     * @param  array<int, array>  $targetFields
     * @param  array<int, array>  $ownFields
     * @return array<int, array>
     */
    private function resolveMappingRules(
        mixed $wanted,
        array $targetFields,
        array $ownFields,
        string $fieldLabel,
        string $path,
        ValidationResult $validation,
    ): array {
        if (! is_array($wanted) || $wanted === []) {
            return [];
        }

        $targetIndex = $this->indexFields($targetFields);
        $ownIndex = $this->indexFields($ownFields);

        $rules = [];
        $seen = [];

        foreach ($wanted as $i => $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $source = $this->lookupField($targetIndex, (string) ($rule['from'] ?? ''));
            $target = $this->lookupField($ownIndex, (string) ($rule['to'] ?? ''));

            if ($source === null || $target === null) {
                $missing = $source === null ? (string) ($rule['from'] ?? '') : (string) ($rule['to'] ?? '');

                $validation->add(ValidationIssue::warning(
                    'relation.mapping_unresolved',
                    "关联字段「{$fieldLabel}」的回填规则引用了不存在的字段「{$missing}」，已忽略该条。",
                    $path,
                ));

                continue;
            }

            // 同一个目标字段被填两次，后写的会盖掉前面的，留第一条就好
            if (isset($seen[$target['id']])) {
                continue;
            }

            $seen[$target['id']] = true;

            $rules[] = [
                'id' => 'map_'.($i + 1).'_'.substr(md5($source['id'].$target['id']), 0, 6),
                'sourceFieldId' => $source['id'],
                'sourceDisplayPath' => $source['label'],
                'sourceType' => $source['type'],
                'targetFieldId' => $target['id'],
                'targetFieldLabel' => $target['label'],
            ];
        }

        return $rules;
    }

    /**
     * @param  array<int, array>  $fields
     * @return array<string, array{id: string, label: string, type: string}>
     */
    private function indexFields(array $fields): array
    {
        $index = [];

        foreach ($fields as $field) {
            $entry = [
                'id' => (string) ($field['id'] ?? ''),
                'label' => (string) ($field['label'] ?? ''),
                'type' => (string) ($field['type'] ?? ''),
            ];

            if ($entry['id'] === '') {
                continue;
            }

            // code 和 label 都能查到同一个字段：模型写映射时两种都可能用
            foreach ([$field['code'] ?? '', $field['label'] ?? ''] as $alias) {
                $folded = $this->fold((string) $alias);

                if ($folded !== '' && ! isset($index[$folded])) {
                    $index[$folded] = $entry;
                }
            }
        }

        return $index;
    }

    /**
     * @param  array<string, array{id: string, label: string, type: string}>  $index
     * @return array{id: string, label: string, type: string}|null
     */
    private function lookupField(array $index, string $needle): ?array
    {
        $folded = $this->fold($needle);

        return $folded === '' ? null : ($index[$folded] ?? null);
    }

    /** 忽略大小写、空白、下划线和常见标点后比较 */
    private function fold(string $value): string
    {
        $folded = mb_strtolower(trim($value));

        return (string) preg_replace('/[\s_\-\x{3000}（）()、,，.。]+/u', '', $folded);
    }
}
