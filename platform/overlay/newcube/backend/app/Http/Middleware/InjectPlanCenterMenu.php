<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 往 GET /api/v1/users/menu 的结果里加一级菜单「套餐中心」（overlay 新增文件，由 PlanCenterBridgeServiceProvider 挂到 api 组）。
 *
 * 企业所有成员都能看（只读）。平台企业不加（菜单里有「平台管理」，或 company-service 订阅快照 is_platform=true），
 * 平台企业的套餐在「平台管理 → 套餐配置」里管。
 * 位置：放在「平台管理」/「个人中心」这类收尾菜单之前，没有则放最后（问卷、写死系统等 overlay 菜单之后）。
 */
class InjectPlanCenterMenu
{
    private const PATH = 'api/v1/users/menu';

    private const ROUTE_KEY = 'plan-center';

    /** 套餐中心排在这些菜单前面 */
    private const BEFORE = ['platform-manage', 'user-center'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || $request->path() !== self::PATH) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        if ($companyId <= 0) {
            return $response;
        }

        $data = $response->getData(true);
        if (! is_array($data) || ! isset($data['menus']) || ! is_array($data['menus'])) {
            return $response;
        }
        $menus = $data['menus'];

        $keys = array_map(static fn ($m) => is_array($m) ? ($m['routeKey'] ?? null) : null, $menus);
        if (in_array(self::ROUTE_KEY, $keys, true) || in_array('platform-manage', $keys, true)) {
            return $response;
        }
        if ($this->isPlatformCompany($request, $companyId)) {
            return $response;
        }

        $entry = ['routeKey' => self::ROUTE_KEY, 'title' => '套餐中心', 'localIcon' => 'menu-package-config'];

        $at = count($menus);
        foreach ($keys as $i => $key) {
            if (in_array($key, self::BEFORE, true)) {
                $at = $i;
                break;
            }
        }
        array_splice($menus, $at, 0, [$entry]);

        $data['menus'] = $menus;
        $response->setData($data);

        return $response;
    }

    /**
     * 平台企业编号只在 company-service 的 PLATFORM_COMPANY_ID 里，网关不知道，问一次订阅快照（3 秒超时）。
     * 问不到就当普通企业处理：页面自己也会显示「平台企业，无需套餐」。
     */
    private function isPlatformCompany(Request $request, int $companyId): bool
    {
        $base = rtrim((string) config('atomic.company_url'), '/');
        if ($base === '') {
            return false;
        }
        try {
            $r = Http::timeout(3)->withHeaders([
                'Accept' => 'application/json',
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) (int) $request->attributes->get('user_id', 0),
            ])->get($base.'/api/v1/companies/me/subscription');

            return $r->successful() && $r->json('is_platform') === true;
        } catch (Throwable) {
            return false;
        }
    }
}
