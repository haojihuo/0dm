<?php

namespace App\Http\Controllers;

use App\Bridge\AssertionCodec;
use App\Bridge\BridgeException;
use App\Bridge\CompanyClient;
use App\Bridge\Payload;
use App\Bridge\Phone;
use App\Bridge\RoleMapper;
use App\Bridge\TenantResolver;
use App\Bridge\TicketService;
use App\Bridge\UsersClient;
use App\Models\BridgeDeptMap;
use App\Models\BridgeMemberMap;
use App\Models\BridgeTenantPlan;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 登录互通（方案 §5.5 A / B / C）。
 *
 *  POST /sso/landing   普惠智巡「进入」→ 隐藏表单 POST assertion → 验签 → 用户 / 企业 / 成员 → 签 Token → ticket → 302 GET landing?ticket
 *  GET  /sso/landing   极简落地页：fetch POST /sso/redeem → 写 localStorage → 跳 vueweb
 *  POST /sso/redeem    一次性兑换 ticket → {token, user_id, company_id}
 *  POST /sso/outbound  津点云 Bearer → 网关 /auth/me → 签 assertion（iss = jdy2）→ {url: 普惠智巡落地页#?systemCode&assertion}
 */
class SsoController extends Controller
{
    public function __construct(
        private readonly AssertionCodec $codec,
        private readonly TenantResolver $tenants,
        private readonly UsersClient $users,
        private readonly CompanyClient $company,
        private readonly RoleMapper $roles,
        private readonly TicketService $tickets,
    ) {}

    // ------------------------------------------------------------------ A. 出站登录接收

    public function landingPost(Request $request): RedirectResponse|Response
    {
        $home = (string) config('bridge.vueweb_home', '/');
        // 表单字段名容错：assertion | token | jwt | id_token（也接受 query 串）
        $assertion = '';
        foreach (['assertion', 'token', 'jwt', 'id_token', 'ticket_jwt'] as $k) {
            $v = $request->input($k, $request->query($k, ''));
            if (is_string($v) && trim($v) !== '') {
                $assertion = trim($v);
                break;
            }
        }
        if ($assertion === '') {
            Log::info('bridge.landing_rejected', ['code' => 'ASSERTION_MISSING', 'status' => 400, 'ip' => $request->ip(),
                'content_type' => (string) $request->header('Content-Type', ''), 'fields' => array_keys($request->all()), 'body_len' => strlen((string) $request->getContent())]);

            return LandingPage::error('缺少凭证', '请从普惠智巡的「外部系统」里点击「进入」。（ASSERTION_MISSING）', 400, $home);
        }
        // systemCode 两种写法都认：对方的编码（yinhuan-bridge，签发方）或我方在对方处登记的编码（jdy2，目标系统）
        $systemCode = trim((string) $request->input('systemCode', $request->input('system_code', '')));
        if ($systemCode !== '' && ! in_array($systemCode, [(string) config('bridge.peer_code'), (string) config('bridge.self_code')], true)) {
            Log::info('bridge.landing_rejected', ['code' => 'SYSTEM_CODE_MISMATCH', 'status' => 400, 'ip' => $request->ip(), 'system_code' => $systemCode]);

            return LandingPage::error('系统编码不匹配', '凭证不是由普惠智巡签发的。（SYSTEM_CODE_MISMATCH：'.e($systemCode).'）', 400, $home);
        }

        try {
            $claims = $this->codec->verify($assertion, (string) config('bridge.peer_code'), (string) config('bridge.self_code'));
            $identity = $this->resolveIdentity($claims);
            $token = $this->users->issueToken($identity['user_id'], $identity['company_id'], 'bridge:'.config('bridge.peer_code'), (bool) config('bridge.reset_initial_password'));
            $ticket = $this->tickets->issue($identity['user_id'], $identity['company_id'], (string) $token['token'], $identity['staff_id'], $request->ip());
        } catch (BridgeException $e) {
            Log::info('bridge.landing_rejected', ['code' => $e->errorCode, 'status' => $e->status, 'ip' => $request->ip()]);

            return LandingPage::error(self::titleFor($e->errorCode), $e->getMessage().'（'.$e->errorCode.'）', $e->status >= 400 ? $e->status : 400, $home);
        } catch (Throwable $e) {
            Log::error('bridge.landing_error', ['error' => $e->getMessage()]);

            return LandingPage::error('暂时无法进入', '津点云侧处理失败，请稍后再试。', 500, $home);
        }

        Log::info('bridge.landing_ok', ['user_id' => $identity['user_id'], 'company_id' => $identity['company_id'], 'staff_id' => $identity['staff_id'], 'created' => $identity['created']]);
        $url = rtrim((string) config('bridge.public_base'), '/').config('bridge.public_prefix').'/sso/landing?ticket='.$ticket;

        return redirect()->away($url, 302)->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function landingGet(Request $request): Response
    {
        $home = (string) config('bridge.vueweb_home', '/');
        if (trim((string) $request->query('ticket', '')) === '') {
            return LandingPage::error('请从普惠智巡进入', '这个页面只接受普惠智巡「外部系统 → 进入」跳转过来的请求。', 400, $home);
        }

        return LandingPage::redeem($home, (string) config('bridge.storage_prefix', 'SOY_'));
    }

    public function redeem(Request $request): JsonResponse
    {
        if (! $request->isJson()) {
            return response()->json(['ok' => false, 'code' => 'JSON_REQUIRED', 'message' => '只接受 JSON'], 415);
        }
        $ticket = (string) $request->input('ticket', '');
        try {
            $data = $this->tickets->redeem($ticket);
        } catch (BridgeException $e) {
            return response()->json($e->toArray(), $e->status);
        }

        return response()->json(['ok' => true] + $data + ['home' => (string) config('bridge.vueweb_home', '/')]);
    }

    // ------------------------------------------------------------------ B. 入站登录（津点云 → 普惠智巡）

    public function outbound(Request $request): JsonResponse|RedirectResponse
    {
        $bearer = (string) $request->bearerToken();
        if ($bearer === '') {
            return response()->json(['ok' => false, 'code' => 'UNAUTHENTICATED', 'message' => '需要津点云登录态（Authorization: Bearer）'], 401);
        }
        if ((string) config('bridge.outbound_secret') === '') {
            // 与入站侧 PeerHmac 一致：密钥没填就不签（空密钥签出的 assertion 对端也验不过）
            return response()->json(['ok' => false, 'code' => 'BRIDGE_NOT_CONFIGURED', 'message' => '桥未配置 BRIDGE_OUTBOUND_SECRET'], 503);
        }
        try {
            $me = $this->gatewayMe($bearer);
        } catch (BridgeException $e) {
            return response()->json($e->toArray(), $e->status);
        }
        $userId = (int) ($me['user_id'] ?? 0);
        $companyId = (int) ($me['company_id'] ?? 0);
        if ($userId <= 0 || $companyId <= 0) {
            return response()->json(['ok' => false, 'code' => 'NO_COMPANY_CONTEXT', 'message' => '当前登录态没有企业上下文'], 409);
        }
        $tenant = $this->tenants->byCompany($companyId);
        $yhTenant = $tenant?->yh_tenant ?? (string) $companyId;
        if ($tenant === null && ! config('bridge.auto_link_tenant')) {
            return response()->json(['ok' => false, 'code' => 'TENANT_NOT_LINKED', 'message' => '当前企业尚未与普惠智巡机构绑定'], 404);
        }
        $phone = Phone::normalize($me['mobile'] ?? null);
        if ($phone === null) {
            return response()->json(['ok' => false, 'code' => 'PHONE_MISSING', 'message' => '当前账号没有手机号，无法进入普惠智巡'], 409);
        }
        $map = BridgeMemberMap::query()->where('company_id', $companyId)->where('jdy_user_id', $userId)->where('status', 'active')->first();
        // /auth/me 的 identity 只是中文标签（企业超级管理员 / 企业成员）；真正的三档身份码取 company-service 的 permission_level
        $permissionLevel = '';
        $displayName = (string) ($me['username'] ?? '');
        try {
            $profile = $this->company->findMemberByUserId($companyId, $userId);
            if ($profile !== null) {
                $permissionLevel = (string) ($profile['permission_level'] ?? '');
                $displayName = (string) ($profile['display_name'] ?? '') ?: $displayName;
            }
        } catch (BridgeException) {
            // 查不到就不带身份码，不影响登录互通
        }
        $claims = [
            'iss' => (string) config('bridge.self_code'),
            'aud' => (string) config('bridge.peer_code'),
            'sub' => (string) $userId,
            'systemCode' => (string) config('bridge.self_code'),
            'tenant' => $yhTenant,
            'companyId' => (string) $companyId,
            'phone' => $phone,
            'name' => $displayName,
            'identity' => $permissionLevel,
            'level' => match ($permissionLevel) { 'super_admin' => 'OWNER', 'admin' => 'ADMIN', 'employee' => 'MEMBER', default => '' },
            'identityName' => (string) ($me['identity'] ?? ''),
            'contract' => (string) config('bridge.contract', '1.0'),
        ];
        if ($map !== null) {
            // 契约 §1.1 的字段名：staff = 普惠智巡成员档案 id；userId 作为补充给对方排障
            $claims['staff'] = is_numeric($map->yh_staff_id) ? (int) $map->yh_staff_id : $map->yh_staff_id;
            $claims['staffId'] = $map->yh_staff_id;
            if ($map->yh_user_id !== null) {
                $claims['userId'] = $map->yh_user_id;
            }
        }
        $assertion = $this->codec->sign($claims, (string) config('bridge.outbound_secret'));
        $url = (string) config('bridge.peer_landing').'#?systemCode='.rawurlencode((string) config('bridge.self_code')).'&assertion='.rawurlencode($assertion);

        if ($request->boolean('redirect')) {
            return redirect()->away($url, 302);
        }

        return response()->json(['ok' => true, 'url' => $url, 'expires_in' => (int) config('bridge.assertion.ttl')]);
    }

    // ------------------------------------------------------------------ 内部

    /**
     * assertion claims → 津点云 user_id / company_id（含自动建号、入企业）。
     *
     * @param  array<string, mixed>  $claims
     * @return array{user_id: int, company_id: int, staff_id: ?string, created: bool}
     */
    private function resolveIdentity(array $claims): array
    {
        $phone = Phone::normalize(Payload::get($claims, ['phone', 'mobile']) ?? Payload::get(is_array($claims['user'] ?? null) ? $claims['user'] : [], ['phone', 'mobile']));
        if ($phone === null) {
            throw new BridgeException('PHONE_MISSING', '凭证里没有有效的手机号', 422);
        }
        $tenantCode = Payload::str($claims, ['tenant', 'tenantId', 'tenant_id', 'tid', 'externalTenantId', 'external_tenant_id', 'companyId', 'company_id']);
        $partnerId = Payload::strOrNull($claims, ['partnerId', 'partner_id', 'ownerId', 'owner_id']);
        $roleMap = Payload::get($claims, ['roleMap', 'role_map']);
        $tenant = $this->tenants->resolve($tenantCode, $partnerId, is_array($roleMap) ? $roleMap : null);
        $companyId = (int) $tenant->company_id;

        // 契约 v1.2 §4.5：TENANT_PLAN 把租户锁定（status ≠ ACTIVE / lowcodeEnabled=false）→ 成员保留，但不能进入
        if ((bool) config('bridge.plan_lock_blocks_sso', true)) {
            $plan = BridgeTenantPlan::forCompany($companyId);
            if ($plan !== null && $plan->locked) {
                throw new BridgeException('TENANT_PLAN_LOCKED', $plan->lockMessage(), 403, ['lockReason' => $plan->lock_reason]);
            }
        }

        $name = Payload::str($claims, ['name', 'displayName', 'display_name', 'realName', 'nickname', 'userName']);
        $level = Payload::strOrNull($claims, ['level', 'role', 'identity', 'bridgeLevel']);
        // 契约 §1.1：staff = 成员档案 id（partner_staff.id，与事件里的 staffId 同一个值），sub = 签发方用户 id。
        // 不能拿 sub 当 staffId，否则同一个人在事件与登录里会落成两条映射。
        $staffId = Payload::strOrNull($claims, ['staff', 'staffId', 'staff_id']);
        $yhUserId = Payload::strOrNull($claims, ['sub', 'userId', 'user_id', 'uid']);
        $yhDeptId = Payload::strOrNull($claims, ['dept', 'deptId', 'dept_id']);
        if ($staffId === null && $yhUserId !== null) {
            // 老版本凭证没有 staff：沿用已有映射里 yh_user_id 相同的那条，避免新建一条以 sub 为键的映射
            $existingMap = BridgeMemberMap::query()->where('company_id', $companyId)->where('yh_user_id', $yhUserId)->first();
            $staffId = $existingMap?->yh_staff_id;
        }

        $user = $this->users->lookupByMobile($phone, $companyId);
        $memberStatus = $user['member_status'] ?? null;
        $created = false;

        if ($user === null || $memberStatus === null) {
            if (! config('bridge.auto_provision')) {
                throw new BridgeException(
                    $user === null ? 'ACCOUNT_NOT_FOUND' : 'NOT_MEMBER',
                    $user === null ? '津点云里没有这个手机号的账号，请先在津点云注册' : '该账号不是本企业成员，请联系企业管理员添加',
                    403
                );
            }
            // 自动建号 + 入企业：走 company-service /org/members（上游自己会建平台账号、入企业、占配额）
            $operator = $this->tenants->operatorId($tenant);
            $deptId = $this->tenants->rootDeptId($tenant);
            if ($yhDeptId !== null) {
                // 凭证带了普惠智巡部门 id 且已有映射 → 直接放进对应部门，否则放根部门
                $mapped = BridgeDeptMap::query()->where('company_id', $companyId)->where('yh_dept_id', $yhDeptId)->where('status', 'active')->value('jdy_dept_id');
                if ($mapped) {
                    $deptId = (int) $mapped;
                }
            }
            $identity = $this->roles->map($level, is_array($tenant->role_map_json) ? $tenant->role_map_json : null);
            $displayName = mb_substr($name !== '' ? $name : Phone::mask($phone), 0, 64);
            try {
                $member = $this->company->createMember($companyId, $operator, [
                    'mobile' => $phone, 'display_name' => $displayName, 'permission_level' => $identity, 'dept_id' => $deptId,
                ]);
            } catch (BridgeException $e) {
                if ($e->status === 409 && str_contains($e->getMessage(), '已是本企业成员')) {
                    $member = $this->company->findMemberByMobile($companyId, $phone) ?? throw $e;
                } else {
                    throw $e;
                }
            }
            $userId = (int) ($member['user_id'] ?? 0);
            if ($userId <= 0) {
                $user = $this->users->lookupByMobile($phone, $companyId);
                $userId = (int) ($user['id'] ?? 0);
            }
            if ($userId <= 0) {
                throw new BridgeException('PROVISION_FAILED', '自动建号后没有拿到用户 id', 409);
            }
            $created = true;
            $iamId = (int) ($member['id'] ?? 0);
        } else {
            $userId = (int) $user['id'];
            if ($memberStatus === 'frozen') {
                throw new BridgeException('MEMBER_FROZEN', '该账号在本企业已被冻结，请联系企业管理员', 403);
            }
            $iamId = null;
            $identity = null;
        }

        if ($staffId !== null) {
            $attrs = ['yh_user_id' => $yhUserId, 'phone' => $phone, 'jdy_user_id' => $userId, 'status' => 'active', 'last_synced_at' => now()];
            if ($iamId) {
                $attrs['jdy_iam_id'] = $iamId;
            }
            if ($identity !== null) {
                $attrs['identity'] = $identity;
            }
            if ($name !== '') {
                $attrs['display_name'] = mb_substr($name, 0, 64);
            }
            if ($level !== null) {
                $attrs['yh_level'] = mb_substr($level, 0, 16);
            }
            BridgeMemberMap::query()->updateOrCreate(['company_id' => $companyId, 'yh_staff_id' => mb_substr($staffId, 0, 64)], $attrs);
        }

        return ['user_id' => $userId, 'company_id' => $companyId, 'staff_id' => $staffId, 'created' => $created];
    }

    /**
     * 网关 /api/v1/auth/me：校验津点云 Bearer 并拿 user_id / company_id / mobile。
     *
     * @return array<string, mixed>
     */
    private function gatewayMe(string $bearer): array
    {
        try {
            $resp = Http::timeout((int) config('bridge.http_timeout'))->acceptJson()
                ->withToken($bearer)
                ->get(config('bridge.gateway_url').'/api/v1/auth/me');
        } catch (ConnectionException $e) {
            throw BridgeException::upstream('网关不可用：'.$e->getMessage());
        }
        if ($resp->status() === 401) {
            throw BridgeException::unauthorized('UNAUTHENTICATED', '津点云登录态无效或已过期');
        }
        if (! $resp->successful()) {
            throw BridgeException::upstream('网关 /auth/me 返回 '.$resp->status());
        }
        $data = $resp->json();
        $me = is_array($data) ? ($data['data'] ?? $data) : [];

        return is_array($me) ? $me : [];
    }

    private static function titleFor(string $code): string
    {
        return match (true) {
            str_starts_with($code, 'ASSERTION_') => '凭证校验失败',
            $code === 'ACCOUNT_NOT_FOUND' => '津点云里没有这个账号',
            $code === 'NOT_MEMBER' => '不是本企业成员',
            $code === 'MEMBER_FROZEN' => '账号已冻结',
            $code === 'TENANT_PLAN_LOCKED' => '套餐未开通或已到期',
            str_starts_with($code, 'TENANT_') || $code === 'COMPANY_NOT_FOUND' => '企业未绑定',
            $code === 'UPSTREAM_UNAVAILABLE' => '津点云服务暂时不可用',
            default => '无法进入津点云',
        };
    }
}
