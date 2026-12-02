<?php

namespace App\Billing;

use App\Models\AiUsageLedger;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 套餐 AI 额度判定与用量汇总。
 *
 *  - 额度 = 套餐 plan_quotas.ai_traffic_quota（点 / 月），来自 PlanLimitClient
 *  - 已用 = 账本按 (company_id, 自然月) 求和（30 秒缓存，记账时失效）
 *  - 平台企业 / unlimited → 不限；额度 0 → 不含 AI；用完 → 超额
 *  - 套餐查不到 → 放行（enforced=false, reason=plan_unavailable），不能因为查不到就把 AI 全停
 */
final class QuotaService
{
    private const USED_TTL = 30;

    public function __construct(
        private readonly PlanLimitClient $plans,
        private readonly Points $points,
    ) {}

    public function enforced(): bool
    {
        return (bool) config('deepseek.quota.enforce', true);
    }

    /**
     * 当前企业本月额度概览（给前端徽章 / 套餐中心 / 判额共用）。
     *
     * @return array{
     *   company_id:int, period:string, limit:int, used:float, remaining:float, percent:int,
     *   unlimited:bool, in_plan:bool, enforced:bool, warn:bool, exhausted:bool,
     *   resets_at:string, resets_at_label:string, tokens_per_point:int, plan_id:?int, scenes:array<string, float>
     * }
     */
    public function summary(int $companyId, bool $withScenes = false): array
    {
        $now = Carbon::now();
        $period = self::period($now);
        $plan = $this->plans->limit($companyId);
        $used = $this->used($companyId, $period);

        $unlimited = $plan !== null && $plan['unlimited'];
        $limit = $plan === null ? 0 : $plan['limit'];
        $inPlan = $plan === null || $unlimited || $limit > 0;
        $enforced = $this->enforced() && $plan !== null && ! $unlimited;
        $remaining = $unlimited || $plan === null ? INF : max(0.0, $limit - $used);
        $percent = $unlimited || $plan === null || $limit <= 0 ? 0 : (int) min(100, floor($used / $limit * 100));
        $warn = (int) config('deepseek.quota.warn_percent', 80);
        $resets = $now->copy()->startOfMonth()->addMonth();

        $summary = [
            'company_id' => $companyId,
            'period' => $period,
            'limit' => $limit,
            'used' => round($used, 2),
            'remaining' => is_infinite($remaining) ? -1.0 : round($remaining, 2),
            'percent' => $percent,
            'unlimited' => $unlimited || $plan === null,
            'in_plan' => $inPlan,
            'enforced' => $enforced,
            'warn' => $enforced && $limit > 0 && $percent >= $warn,
            'exhausted' => $enforced && $limit > 0 && $used >= $limit,
            'resets_at' => $resets->toDateString(),
            'resets_at_label' => $resets->format('n 月 j 日'),
            'tokens_per_point' => $this->points->tokensPerPoint(),
            'plan_id' => $plan['plan_id'] ?? null,
            'plan_available' => $plan !== null,
            'scenes' => [],
        ];
        if ($withScenes) {
            $summary['scenes'] = $this->byScene($companyId, $period);
        }

        return $summary;
    }

    /**
     * 动作开始前判额。$need = 这个动作要求的最低余额（点），0 表示只要还有余额就行。
     *
     * @throws QuotaException
     */
    public function assertAvailable(int $companyId, float $need = 0.0): array
    {
        $summary = $this->summary($companyId);
        if (! $summary['enforced']) {
            return $summary;
        }
        if ($summary['limit'] <= 0) {
            throw QuotaException::notInPlan($summary);
        }
        $remaining = (float) $summary['remaining'];
        if ($remaining <= 0 || ($need > 0 && $remaining < $need)) {
            throw QuotaException::exceeded($summary, $need);
        }

        return $summary;
    }

    public function used(int $companyId, ?string $period = null): float
    {
        $period ??= self::period(Carbon::now());

        return (float) Cache::remember(self::usedCacheKey($companyId, $period), self::USED_TTL, static function () use ($companyId, $period): float {
            return (float) AiUsageLedger::query()
                ->where('company_id', $companyId)
                ->where('period', $period)
                ->sum('points');
        });
    }

    /** @return array<string, float> 场景 → 点数 */
    public function byScene(int $companyId, ?string $period = null): array
    {
        $period ??= self::period(Carbon::now());
        $rows = AiUsageLedger::query()
            ->select('scene', DB::raw('SUM(points) as points'), DB::raw('COUNT(*) as calls'))
            ->where('company_id', $companyId)
            ->where('period', $period)
            ->groupBy('scene')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->scene] = round((float) $row->points, 2);
        }
        arsort($out);

        return $out;
    }

    /**
     * 最近 N 个月的月度汇总（企业管理员「AI 用量」用）。
     *
     * @return list<array{period:string, points:float, calls:int}>
     */
    public function months(int $companyId, int $count = 6): array
    {
        $count = max(1, min(24, $count));
        $from = Carbon::now()->startOfMonth()->subMonths($count - 1);
        $rows = AiUsageLedger::query()
            ->select('period', DB::raw('SUM(points) as points'), DB::raw('COUNT(*) as calls'))
            ->where('company_id', $companyId)
            ->where('period', '>=', self::period($from))
            ->groupBy('period')
            ->orderBy('period')
            ->get();

        return $rows->map(static fn ($r): array => [
            'period' => (string) $r->period,
            'points' => round((float) $r->points, 2),
            'calls' => (int) $r->calls,
        ])->values()->all();
    }

    public static function period(CarbonInterface $at): string
    {
        return $at->format('Y-m');
    }

    public static function usedCacheKey(int $companyId, string $period): string
    {
        return "ai_quota:used:{$companyId}:{$period}";
    }
}
