<?php

namespace App\Tools\Binding;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Models\AiTool;
use App\Models\AiToolVersion;
use App\Tools\Capabilities\TencentOcr;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use App\Tools\Templates\TemplateRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 知识包 / AI 生成系统时：按表单名关键词自动确保企业有对应工具，并 bind 到第一个合适的图片字段。
 * 确定性执行（不经模型），所以「至少一个行业知识包的生成结果默认携带工具」可测。
 */
class ToolAutoBinder
{
    /**
     * 表单名关键词 → 内置模板 key（按优先级，命中第一个就挂）。
     *
     * @var list<array{keywords: list<string>, template: string}>
     */
    public const RULES = [
        ['keywords' => ['隐患', '随手拍', '排查记录'], 'template' => 'hazard_photo'],
        ['keywords' => ['特种作业', '证书', '持证', '资质台账'], 'template' => 'cert_recognize'],
        ['keywords' => ['铭牌', '设备台账', '设备档案'], 'template' => 'nameplate_extract'],
        ['keywords' => ['营业执照', '供应商档案', '承包商档案', '客户档案'], 'template' => 'biz_license'],
        ['keywords' => ['发票', '报销'], 'template' => 'vat_invoice'],
        ['keywords' => ['银行卡', '收款账户'], 'template' => 'bank_card'],
        ['keywords' => ['行驶证', '车辆档案'], 'template' => 'vehicle_license'],
        ['keywords' => ['驾驶证', '驾驶员'], 'template' => 'driver_license'],
    ];

    public function __construct(
        private readonly TemplateRegistry $templates = new TemplateRegistry,
        private readonly ToolCatalog $catalog = new ToolCatalog,
    ) {}

    /**
     * @return array{blueprint: Blueprint, bound: int, ensured: list<string>, skipped: list<string>}
     */
    public function apply(Blueprint $blueprint, int $companyId, int $userId): array
    {
        if ($companyId <= 0) {
            return ['blueprint' => $blueprint, 'bound' => 0, 'ensured' => [], 'skipped' => ['no_company']];
        }

        $bound = 0;
        $ensured = [];
        $skipped = [];
        $tools = $this->catalog->forCompany($companyId);
        $working = $blueprint;

        foreach ($blueprint->forms() as $formKey => $form) {
            if (! is_array($form)) {
                continue;
            }
            $name = (string) ($form['title'] ?? $form['name'] ?? $form['formSchema']['title'] ?? $formKey);
            $rule = $this->matchRule($name);
            if ($rule === null) {
                $skipped[] = $name.':no_rule';

                continue;
            }
            $tool = $this->ensurePublishedTool($companyId, $userId, $rule['template'], $ensured);
            if ($tool === null) {
                $skipped[] = $name.':no_tool:'.$rule['template'];

                continue;
            }
            if (! isset($tools[$tool['id']])) {
                $tools[$tool['id']] = $tool;
            }
            $host = $this->firstImageField($working->fields((string) $formKey));
            $op = [
                'op' => 'bind_ai_tool',
                'formKey' => (string) $formKey,
                'toolId' => $tool['id'],
                'hostFieldId' => $host['id'] !== '' ? $host['id'] : null,
                'hostLabel' => $host['label'],
                'trigger' => 'auto_on_upload',
            ];
            try {
                $patcher = new BlueprintPatcher($tools);
                $outcome = $patcher->apply($working, [$op]);
                $working = $outcome['blueprint'];
                $bound++;
            } catch (\Throwable $e) {
                Log::info('ai_tool.auto_bind_skipped', ['form' => $name, 'template' => $rule['template'], 'error' => $e->getMessage()]);
                $skipped[] = $name.':'.$e->getMessage();
            }
        }

        return ['blueprint' => $working, 'bound' => $bound, 'ensured' => $ensured, 'skipped' => $skipped];
    }

    /** @return array{keywords: list<string>, template: string}|null */
    public function matchRule(string $formName): ?array
    {
        foreach (self::RULES as $rule) {
            foreach ($rule['keywords'] as $kw) {
                if ($kw !== '' && str_contains($formName, $kw)) {
                    return $rule;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $ensured
     * @return array{id: int, name: string, description: string, category: string, version: int, definition: ToolDefinition, has_judgement: bool}|null
     */
    private function ensurePublishedTool(int $companyId, int $userId, string $templateKey, array &$ensured): ?array
    {
        $existing = AiTool::query()
            ->where('company_id', $companyId)
            ->where('source', AiTool::SOURCE_BUILTIN)
            ->where('source_key', $templateKey)
            ->where('status', AiTool::STATUS_PUBLISHED)
            ->where('version', '>', 0)
            ->orderByDesc('id')
            ->first();
        if ($existing !== null) {
            return $this->catalogEntry($existing);
        }

        $template = $this->templates->get($templateKey);
        if ($template === null) {
            return null;
        }
        $mode = (string) (($template['definition']['logic']['mode'] ?? '') ?: '');
        if ($mode === 'ocr' && ! app(TencentOcr::class)->isConfigured()) {
            return null;
        }

        $tool = DB::transaction(function () use ($companyId, $userId, $template, $templateKey): AiTool {
            $model = AiTool::query()->create([
                'company_id' => $companyId,
                'key' => $this->uniqueKey($companyId, (string) $template['name'], $templateKey),
                'name' => (string) $template['name'],
                'description' => (string) ($template['description'] ?? ''),
                'icon' => (string) ($template['icon'] ?? 'MagicStick'),
                'category' => (string) ($template['category'] ?? 'recognize'),
                'visibility' => AiTool::VISIBILITY_COMPANY,
                'status' => AiTool::STATUS_DRAFT,
                'version' => 0,
                'draft' => $template['definition'],
                'source' => AiTool::SOURCE_BUILTIN,
                'source_key' => $templateKey,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            AiToolVersion::query()->create([
                'tool_id' => $model->id,
                'version' => 1,
                'definition' => $template['definition'],
                'note' => '知识包生成时自动创建',
                'published_by' => $userId,
                'published_at' => now(),
            ]);
            $model->status = AiTool::STATUS_PUBLISHED;
            $model->version = 1;
            $model->save();

            return $model;
        });
        $ensured[] = $templateKey;

        return $this->catalogEntry($tool);
    }

    /** @return array{id: int, name: string, description: string, category: string, version: int, definition: ToolDefinition, has_judgement: bool}|null */
    private function catalogEntry(AiTool $tool): ?array
    {
        $raw = AiToolVersion::definitionOf($tool->id, (int) $tool->version);
        if ($raw === null) {
            return null;
        }
        try {
            $def = ToolDefinition::fromArray($raw);
        } catch (ToolDefinitionException) {
            return null;
        }

        return [
            'id' => (int) $tool->id,
            'name' => (string) $tool->name,
            'description' => (string) $tool->description,
            'category' => (string) $tool->category,
            'version' => (int) $tool->version,
            'definition' => $def,
            'has_judgement' => $def->hasJudgementOutput(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @return array{id: string, label: string}
     */
    private function firstImageField(array $fields): array
    {
        foreach ($fields as $f) {
            if (! is_array($f)) {
                continue;
            }
            $type = (string) ($f['type'] ?? '');
            if (in_array($type, ['image_upload', 'image', 'upload_image'], true)) {
                return ['id' => (string) ($f['id'] ?? ''), 'label' => (string) ($f['label'] ?? $f['title'] ?? '图片')];
            }
        }

        return ['id' => '', 'label' => '现场照片'];
    }

    private function uniqueKey(int $companyId, string $name, ?string $prefer): string
    {
        $base = $prefer !== null && $prefer !== '' ? $prefer : Str::slug($name, '_');
        $base = preg_replace('/[^a-z0-9_]+/', '_', strtolower($base)) ?: 'tool';
        $base = substr($base, 0, 40);
        $key = $base;
        $i = 2;
        while (AiTool::query()->where('company_id', $companyId)->where('key', $key)->exists()) {
            $key = substr($base, 0, 36).'_'.$i;
            $i++;
        }

        return $key;
    }
}
