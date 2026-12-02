<?php

namespace App\Bridge;

use App\Models\BridgeTenant;
use App\Models\BridgeTenantPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 契约 v1.2 §4.5 TENANT_PLAN：普惠智巡推来的租户套餐快照 → bridge_tenant_plan。
 *
 *  - 乱序保护：snapshotAt 比已应用的更早 → 丢弃（调用方返回 2xx）
 *  - 锁定：status ≠ ACTIVE 或 lowcodeEnabled = false → locked（只读、SSO 不让进；数据不删）。
 *    status = NONE 是否锁定可配（BRIDGE_PLAN_LOCK_NONE，默认按契约锁定）
 *  - seats：成员席位上限，OrgSyncService 新增成员时校验；null 不限（用津点云自己的套餐档兜底）
 *  - 到期判定以对方推送的 status 为准，这里不按 endAt 自己提前锁
 */
final class TenantPlanService
{
    public function __construct(private readonly bool $lockOnNone = true) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{applied: bool, reason?: string, plan: array<string, mixed>}
     */
    public function apply(BridgeTenant $tenant, array $data, string $eventId): array
    {
        $companyId = (int) $tenant->company_id;
        $snapshotAt = self::time(Payload::strOrNull($data, ['snapshotAt', 'snapshot_at'])) ?? CarbonImmutable::now();

        $row = BridgeTenantPlan::forCompany($companyId) ?? new BridgeTenantPlan(['company_id' => $companyId]);
        if ($row->exists && $row->snapshot_at !== null && $snapshotAt->lt($row->snapshot_at)) {
            Log::info('bridge.tenant_plan_stale', ['company_id' => $companyId, 'event_id' => $eventId,
                'incoming' => $snapshotAt->toDateTimeString(), 'applied' => $row->snapshot_at->toDateTimeString()]);

            return ['applied' => false, 'reason' => 'STALE_SNAPSHOT', 'plan' => $row->toView()];
        }

        $status = strtoupper(Payload::str($data, ['status', 'planStatus', 'plan_status'])) ?: BridgeTenantPlan::STATUS_NONE;
        $lowcode = Payload::get($data, ['lowcodeEnabled', 'lowcode_enabled']);
        $lowcodeEnabled = $lowcode === null ? true : filter_var($lowcode, FILTER_VALIDATE_BOOL);
        $seatsRaw = Payload::get($data, ['seats']);
        $seats = is_numeric($seatsRaw) && (int) $seatsRaw >= 0 ? (int) $seatsRaw : null;
        $quotas = Payload::get($data, ['quotas']);
        $quotas = is_array($quotas) ? $quotas : null;
        if ($seats === null && is_array($quotas) && is_numeric($quotas['EXT_LOWCODE_SEATS'] ?? null)) {
            $seats = max(0, (int) $quotas['EXT_LOWCODE_SEATS']);
        }
        $tier = Payload::int($data, ['tierLevel', 'tier_level'], 0);

        [$locked, $reason] = $this->lockState($status, $lowcodeEnabled);
        $wasLocked = $row->exists && (bool) $row->locked;

        $row->fill([
            'yh_tenant' => mb_substr((string) $tenant->yh_tenant, 0, 64),
            'partner_no' => self::cut(Payload::strOrNull($data, ['partnerNo', 'partner_no']), 64),
            'plan_code' => self::cut(Payload::strOrNull($data, ['planCode', 'plan_code']), 64),
            'plan_name' => self::cut(Payload::strOrNull($data, ['planName', 'plan_name']), 128),
            'tier_level' => max(0, min(65535, $tier)),
            'status' => mb_substr($status, 0, 16),
            'start_at' => self::time(Payload::strOrNull($data, ['startAt', 'start_at'])),
            'end_at' => self::time(Payload::strOrNull($data, ['endAt', 'end_at'])),
            'seats' => $seats,
            'quotas_json' => $quotas,
            'lowcode_enabled' => $lowcodeEnabled,
            'entitlement_version' => is_numeric($v = Payload::get($data, ['entitlementVersion', 'entitlement_version'])) ? (int) $v : null,
            'partner_status' => self::cut(Payload::strOrNull($data, ['partnerStatus', 'partner_status']), 16),
            'snapshot_at' => $snapshotAt,
            'locked' => $locked,
            'lock_reason' => $locked ? $reason : null,
            'plan_json' => $data,
            'event_id' => mb_substr($eventId, 0, 96),
            'applied_at' => now(),
        ])->save();

        $tenant->last_event_at = now();
        $tenant->save();

        Log::info('bridge.tenant_plan_applied', ['company_id' => $companyId, 'event_id' => $eventId, 'status' => $status,
            'plan_code' => $row->plan_code, 'seats' => $seats, 'lowcode' => $lowcodeEnabled, 'locked' => $locked,
            'lock_changed' => $wasLocked !== $locked]);

        return ['applied' => true, 'plan' => $row->toView()];
    }

    /** @return array{0: bool, 1: ?string} */
    private function lockState(string $status, bool $lowcodeEnabled): array
    {
        if (! $lowcodeEnabled) {
            return [true, BridgeTenantPlan::LOCK_LOWCODE_DISABLED];
        }

        return match ($status) {
            BridgeTenantPlan::STATUS_ACTIVE => [false, null],
            BridgeTenantPlan::STATUS_EXPIRED => [true, BridgeTenantPlan::LOCK_PLAN_EXPIRED],
            BridgeTenantPlan::STATUS_NONE => [$this->lockOnNone, BridgeTenantPlan::LOCK_PLAN_NONE],
            default => [true, 'PLAN_'.mb_substr($status, 0, 26)],
        };
    }

    private static function time(?string $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private static function cut(?string $value, int $len): ?string
    {
        return $value === null || $value === '' ? null : mb_substr($value, 0, $len);
    }
}
