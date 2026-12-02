<?php

namespace App\Billing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 企业当前套餐的 AI 额度（点 / 月）。
 *
 * 走 company-service 既有内部接口 GET /api/v1/internal/plan-quota-limits?keys=ai_traffic_quota
 *   → { plan_id, limits: { ai_traffic_quota: N }, unlimited }
 * 平台企业 unlimited=true；套餐里没配这个键时 company-service 按 0 返回（= 该套餐不含 AI）。
 * 查不到（服务不可达 / 5xx）返回 null，调用方放行并记日志。
 */
final class PlanLimitClient
{
    public const QUOTA_KEY = 'ai_traffic_quota';

    /**
     * @return array{plan_id: ?int, limit: int, unlimited: bool}|null
     */
    public function limit(int $companyId): ?array
    {
        if ($companyId <= 0) {
            return null;
        }
        $ttl = max(5, (int) config('deepseek.quota.limit_cache_ttl', 300));

        $cached = Cache::get(self::cacheKey($companyId));
        if (is_array($cached)) {
            return $cached;
        }

        $resolved = $this->fetch($companyId);
        if ($resolved !== null) {
            Cache::put(self::cacheKey($companyId), $resolved, $ttl);
        }

        return $resolved;
    }

    public static function forget(int $companyId): void
    {
        Cache::forget(self::cacheKey($companyId));
    }

    public static function cacheKey(int $companyId): string
    {
        return 'ai_quota:limit:'.$companyId;
    }

    /** @return array{plan_id: ?int, limit: int, unlimited: bool}|null */
    private function fetch(int $companyId): ?array
    {
        $base = rtrim((string) config('atomic.company_url'), '/');
        if ($base === '') {
            return null;
        }

        try {
            $response = Http::timeout(6)
                ->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId])
                ->get($base.'/api/v1/internal/plan-quota-limits', ['keys' => self::QUOTA_KEY]);
            $body = $response->json();
            if (! $response->successful() || ! is_array($body) || ! array_key_exists('limits', $body)) {
                Log::warning('ai.quota.limit_lookup_failed', ['company_id' => $companyId, 'status' => $response->status()]);

                return null;
            }

            $unlimited = ! empty($body['unlimited']);
            $raw = is_array($body['limits']) ? ($body['limits'][self::QUOTA_KEY] ?? 0) : 0;
            $limit = is_numeric($raw) ? (int) min((float) $raw, PHP_INT_MAX) : 0;

            return [
                'plan_id' => isset($body['plan_id']) && is_numeric($body['plan_id']) ? (int) $body['plan_id'] : null,
                'limit' => max(0, $limit),
                // 套餐中心约定 ≥ 10 亿当作「不限」
                'unlimited' => $unlimited || $limit >= 1_000_000_000,
            ];
        } catch (Throwable $e) {
            Log::warning('ai.quota.limit_lookup_exception', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
