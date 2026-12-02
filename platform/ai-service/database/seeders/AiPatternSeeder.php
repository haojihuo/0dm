<?php

namespace Database\Seeders;

use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Models\AiPattern;
use Illuminate\Database\Seeder;

/**
 * 把内置骨架写进 ai_pattern_library。
 *
 * 代码里已经有一份内置兜底，这里再入库是为了让运维能改：调一下审批层级的措辞、
 * 加一种本行业特有的单据版式，不用发版。code 是稳定编码，重复执行只更新不新增。
 */
class AiPatternSeeder extends Seeder
{
    public function run(): void
    {
        $this->seed(AiPattern::KIND_APPROVAL_FLOW, PatternCatalog::builtinApproval(), [
            'single_approver' => ['一级审批', 'approval'],
            'two_level' => ['两级审批', 'approval'],
            'owner_then_leader' => ['负责人审批', 'approval'],
            'owner_then_safety' => ['安全会签', 'safety'],
            'owner_safety_leader' => ['安全三级', 'safety'],
            'owner_safety_workshop_plant' => ['作业票四级', 'safety'],
            'safety_confirm_only' => ['安全确认', 'safety'],
            'dept_then_main' => ['上报主要负责人', 'safety'],
            'amount_threshold' => ['金额分级', 'approval'],
        ]);

        $this->seed(AiPattern::KIND_PRINT_TEMPLATE, PatternCatalog::builtinPrint(), [
            'standard_document' => ['单据', 'document'],
            'simple_record' => ['档案', 'document'],
            'work_permit' => ['作业票', 'safety'],
            'inspection_checklist' => ['检查表', 'safety'],
            'detail_label' => ['标签', 'label'],
        ]);
    }

    /**
     * @param  array<string, array>  $patterns
     * @param  array<string, array{0: string, 1: string}>  $meta  code => [关键词, 分类]
     */
    private function seed(string $kind, array $patterns, array $meta): void
    {
        $sort = 0;

        foreach ($patterns as $code => $pattern) {
            [$keyword, $category] = $meta[$code] ?? [$pattern['name'], 'general'];

            AiPattern::updateOrCreate(
                ['code' => $code],
                [
                    'kind' => $kind,
                    'name' => $pattern['name'],
                    'category' => $category,
                    'description' => $pattern['description'] ?? '',
                    'skeleton_json' => $pattern['skeleton'],
                    'param_schema' => null,
                    'keywords' => [$keyword],
                    'sort_order' => $sort += 10,
                    'is_active' => true,
                ],
            );
        }
    }
}
