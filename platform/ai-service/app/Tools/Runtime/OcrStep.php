<?php

namespace App\Tools\Runtime;

use App\Billing\QuotaService;
use App\Billing\UsageContext;
use App\Models\AiToolRun;
use App\Models\AiUsageLedger;
use App\Tools\Capabilities\TencentOcr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 一次标准证照识别：调腾讯云 OCR，成功后按固定点数记一行账。
 * 单步处理的 OCR 工具和工作流里的「标准证照识别」节点共用。
 */
class OcrStep
{
    public function __construct(private readonly TencentOcr $ocr) {}

    /**
     * @param  array{mime: string, base64: string}  $image
     * @return array{values: array<string, mixed>, model: string}
     *
     * @throws ToolException
     */
    public function recognize(string $template, array $image, RunContext $ctx, AiToolRun $run): array
    {
        $r = $this->ocr->recognize($template, ['mime' => $image['mime'], 'base64' => $image['base64']]);
        $model = 'tencent-ocr:'.$template;
        $this->charge($ctx, $run, $model);

        return ['values' => $r['values'], 'model' => $model];
    }

    private function charge(RunContext $ctx, AiToolRun $run, string $model): void
    {
        $points = max(0.0, (float) config('tools.ocr.points', 0.5));
        if ($ctx->companyId <= 0 || $points <= 0) {
            return;
        }
        try {
            $now = now();
            AiUsageLedger::query()->create([
                'company_id' => $ctx->companyId,
                'user_id' => $ctx->userId > 0 ? $ctx->userId : null,
                'period' => QuotaService::period($now),
                'scene' => UsageContext::SCENE_TOOL,
                'ref_type' => 'tool_run',
                'ref_id' => $run->id,
                'model' => mb_substr($model, 0, 64),
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'cache_hit_tokens' => 0,
                'multiplier' => 1,
                'points' => $points,
                'created_at' => $now,
            ]);
            Cache::forget(QuotaService::usedCacheKey($ctx->companyId, QuotaService::period($now)));
        } catch (Throwable $e) {
            Log::error('ai_tool.ocr_charge_failed', ['run_id' => $run->id, 'error' => $e->getMessage()]);
        }
    }
}
