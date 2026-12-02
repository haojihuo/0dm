<?php

namespace App\Services\BridgePlan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 网关 → 身份桥（jdy2/bridge-service，127.0.0.1:9216）：某企业是否已绑定普惠智巡机构、套餐快照（契约 v1.2 §4.5 TENANT_PLAN）、是否锁定。
 * overlay 新增文件；套餐中心与只读守卫共用。结果缓存 60 秒（桥不可达时 fail-open，缓存 20 秒的「未知」）。
 *
 * .env：ATOMIC_BRIDGE_URL=http://127.0.0.1:9216   BRIDGE_INTERNAL_TOKEN=<与 bridge-service 同一把内部口令>
 */
final class BridgePlanClient
{
    private const TTL_OK = 60;

    private const TTL_FAIL = 20;

    public static function configured(): bool
    {
        return trim((string) config('atomic.bridge_url', '')) !== '' && trim((string) config('atomic.bridge_internal_token', '')) !== '';
    }

    public static function cacheKey(int $companyId): string
    {
        return 'bridge_tenant_plan:'.$companyId;
    }

    public static function forget(int $companyId): void
    {
        if ($companyId > 0) {
            Cache::forget(self::cacheKey($companyId));
        }
    }

    /**
     * @return array{bound: bool, locked: bool, managed_by?: string, tenant?: array<string, mixed>|null, plan?: array<string, mixed>|null, lock_reason?: ?string, lock_message?: ?string}|null
     *         null = 桥未配置 / 不可达（调用方按「不知道」处理，不锁、不改页面）
     */
    public static function lookup(int $companyId): ?array
    {
        if ($companyId <= 0 || ! self::configured()) {
            return null;
        }
        $key = self::cacheKey($companyId);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return ($cached['_unknown'] ?? false) ? null : $cached;
        }

        $base = rtrim((string) config('atomic.bridge_url'), '/');
        try {
            $r = Http::timeout(4)->acceptJson()
                ->withHeaders(['X-Internal-Token' => (string) config('atomic.bridge_internal_token')])
                ->get($base.'/internal/tenant-plan', ['company_id' => $companyId]);
            $body = $r->json();
            if ($r->successful() && is_array($body) && ($body['ok'] ?? false) === true) {
                $out = [
                    'bound' => (bool) ($body['bound'] ?? false),
                    'locked' => (bool) ($body['locked'] ?? false),
                    'managed_by' => (string) ($body['managed_by'] ?? '普惠智巡'),
                    'tenant' => is_array($body['tenant'] ?? null) ? $body['tenant'] : null,
                    'plan' => is_array($body['plan'] ?? null) ? $body['plan'] : null,
                    'lock_reason' => isset($body['lock_reason']) ? (string) $body['lock_reason'] : null,
                    'lock_message' => isset($body['lock_message']) ? (string) $body['lock_message'] : null,
                ];
                Cache::put($key, $out, self::TTL_OK);

                return $out;
            }
            Log::warning('bridge_plan.lookup_failed', ['company_id' => $companyId, 'status' => $r->status()]);
        } catch (Throwable $e) {
            Log::warning('bridge_plan.lookup_exception', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }
        Cache::put($key, ['_unknown' => true], self::TTL_FAIL);

        return null;
    }
}
