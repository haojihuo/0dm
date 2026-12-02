<?php

namespace App\Http\Middleware;

use App\Billing\QuotaException;
use App\Billing\QuotaService;
use App\Billing\UsageContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 套餐额度闸门（挂在 AiAccessControl 之后）。
 *
 *  1. 给这次请求打上记账上下文（企业 / 用户 / 场景），同步调用模型的接口（问数流式、修改等）据此落账。
 *  2. 会花钱的写操作开始前判额：套餐额度 0 → 403 AI_NOT_IN_PLAN；用完 → 409 AI_QUOTA_EXCEEDED。
 *     GET / HEAD、内部回报接口、不调模型的写操作（发布 / 同步 / 确认 / 回滚 / 权限名单 / 取消 / 删除）一律放行。
 *  3. 进行中不中断（原则：不半途而废）；长动作（流水线 / 演示数据 / 报告 / 编译知识）要求起步余额，避免跑一半被掐。
 */
class PlanGate
{
    /**
     * 相对路径正则 → [scene, min_points 配置键|null]。按顺序匹配，只对非 GET 生效。
     *
     * @var list<array{0:string,1:string,2:?string}>
     */
    private const COSTLY = [
        ['#^sessions/\d+/pipeline/(start|advance|stream)$#', UsageContext::SCENE_GENERATE, 'pipeline'],
        ['#^sessions/\d+/(clarify|outline|fields|relations|artifacts|precheck)(/|$)#', UsageContext::SCENE_GENERATE, null],
        ['#^sessions/\d+/pipeline/(autofix|fill-missing)$#', UsageContext::SCENE_MODIFY, null],
        ['#^sessions/\d+/modify$#', UsageContext::SCENE_MODIFY, null],
        ['#^sessions/\d+/(chat|proposals/\d+/(answer|refine))$#', UsageContext::SCENE_CHAT, null],
        ['#^sessions/\d+/demo-data$#', UsageContext::SCENE_DEMO, 'demo'],
        ['#^sessions$#', UsageContext::SCENE_GENERATE, null],
        ['#^experts/\d+/knowledge(/\d+/compile)?$#', UsageContext::SCENE_EXPERT, 'expert'],
        ['#^experts/route-test$#', UsageContext::SCENE_EXPERT, null],
        ['#^insight/reports(/|$)#', UsageContext::SCENE_REPORT, 'report'],
        ['#^insight/sessions/\d+/chat(/stream)?$#', UsageContext::SCENE_INSIGHT, null],
        ['#^insight/systems/\d+/semantics#', UsageContext::SCENE_INSIGHT, null],
        // AI 小工具：运行 / 测试台 / AI 生成工具草稿都调模型
        ['#^tools/\d+/(run|test)$#', UsageContext::SCENE_TOOL, 'tool'],
        ['#^tools/(ai-draft|ai-refine)$#', UsageContext::SCENE_TOOL, 'tool'],
    ];

    /** 不判额但要带记账上下文的只读 / 轻量接口按路径前缀猜场景 */
    private const SCENE_BY_PREFIX = [
        'insight/reports' => UsageContext::SCENE_REPORT,
        'insight' => UsageContext::SCENE_INSIGHT,
        'experts' => UsageContext::SCENE_EXPERT,
        'sessions' => UsageContext::SCENE_GENERATE,
        'tools' => UsageContext::SCENE_TOOL,
    ];

    public function __construct(
        private readonly QuotaService $quota,
        private readonly UsageContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $rel = trim((string) preg_replace('#^api/v1/ai/?#', '', $request->path()), '/');
        $method = strtoupper($request->method());
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);

        if ($companyId > 0 && ! str_starts_with($rel, 'internal/')) {
            $this->context->set($companyId, $userId, $this->sceneOf($rel));
        }

        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) || $companyId <= 0 || ! $this->quota->enforced()) {
            return $next($request);
        }

        $match = $this->costly($rel);
        if ($match === null) {
            return $next($request);
        }
        [$scene, $minKey] = $match;
        $this->context->tag($scene);

        $need = $minKey !== null ? max(0.0, (float) config("deepseek.quota.min_points.{$minKey}", 0)) : 0.0;
        try {
            $this->quota->assertAvailable($companyId, $need);
        } catch (QuotaException $e) {
            return response()->json($e->toResponse(), $e->status);
        }

        return $next($request);
    }

    /** @return array{0:string,1:?string}|null */
    private function costly(string $rel): ?array
    {
        foreach (self::COSTLY as [$pattern, $scene, $minKey]) {
            if (preg_match($pattern, $rel) === 1) {
                return [$scene, $minKey];
            }
        }

        return null;
    }

    private function sceneOf(string $rel): string
    {
        foreach (self::SCENE_BY_PREFIX as $prefix => $scene) {
            if (str_starts_with($rel, $prefix)) {
                return $scene;
            }
        }

        return UsageContext::SCENE_OTHER;
    }
}
