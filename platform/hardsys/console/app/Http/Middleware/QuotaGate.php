<?php

namespace App\Http\Middleware;

use App\Billing\QuotaClient;
use App\Billing\QuotaDenied;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 企业 AI 额度闸门（挂在 hs.admin 之后，只对会调模型的写操作生效；GET 一律放行）。
 * 规则在 ai-service（套餐额度 / 本月已用），这里只在动作开始前问一次：
 *   pm/start               → 起步余额 ≥ min_points.pm
 *   pm/prototype、revise   → 起步余额 ≥ min_points.proto
 *   pipeline/start         → 起步余额 ≥ min_points.pipeline（第 4 批）
 *   pm/answer|message|defaults|resume|plan、plans/{id}（手改回填）→ 只要还有余额
 * 进行中的任务不中断（原则：不半途而废）。
 */
class QuotaGate
{
    /** @var list<array{0:string,1:string}> 路径正则 → min_points 键（'' = 只要有余额） */
    private const COSTLY = [
        ['#/pm/start$#', 'pm'],
        ['#/pm/prototype$#', 'proto'],
        ['#/prototypes/\d+/revise$#', 'proto'],
        ['#/pipeline/start$#', 'pipeline'],
        ['#/pipeline/\d+/rerun$#', ''],
        ['#/pm/(answer|message|defaults|resume|plan)$#', ''],
        ['#/plans/\d+$#', ''],
    ];

    public function __construct(private readonly QuotaClient $quota) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true) || ! $this->quota->enforced()) {
            return $next($request);
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        if ($companyId <= 0) {
            return $next($request);
        }
        $path = '/'.trim($request->path(), '/');
        foreach (self::COSTLY as [$pattern, $action]) {
            if (preg_match($pattern, $path) === 1) {
                try {
                    $this->quota->assertAvailable($companyId, $action);
                } catch (QuotaDenied $e) {
                    return response()->json($e->toResponse(), $e->status);
                }
                break;
            }
        }

        return $next($request);
    }
}
