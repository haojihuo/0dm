<?php

namespace App\Survey;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 只读地问平台 company-service：这个成员在企业里是什么等级。
 * 与 hardsys / ai-service 同一接口（/api/v1/internal/admin-perm/effective），上游零改动。
 * 出错一律当作 employee：拿不到就按最小权限算。
 */
final class PlatformProbe
{
    public function __construct(private readonly string $companyUrl, private readonly int $ttl) {}

    /** super_admin / admin / employee */
    public function permissionLevel(int $companyId, int $userId): string
    {
        if ($companyId <= 0 || $userId <= 0) {
            return 'employee';
        }
        if ($this->companyUrl === '') {
            return 'employee';
        }

        return Cache::remember("survey:level:{$companyId}:{$userId}", max(1, $this->ttl), function () use ($companyId, $userId): string {
            try {
                $resp = Http::timeout(5)->acceptJson()->withHeaders([
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) $userId,
                ])->get($this->companyUrl.'/api/v1/internal/admin-perm/effective', ['user_id' => $userId]);
                $level = $resp->successful() ? ($resp->json('permission_level') ?? '') : '';

                return in_array($level, ['super_admin', 'admin', 'employee'], true) ? $level : 'employee';
            } catch (Throwable $e) {
                Log::warning('survey.platform_probe_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

                return 'employee';
            }
        });
    }
}
