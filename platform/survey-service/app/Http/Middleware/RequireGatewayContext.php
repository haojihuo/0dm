<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 管理接口只接受网关透传的租户上下文（X-Company-Id / X-User-Id）。
 * 本服务只监听 127.0.0.1，浏览器到不了这里；这两个头由网关 bridge 根据登录态盖上。
 */
class RequireGatewayContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少租户上下文'], 401);
        }

        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);
        $name = (string) $request->headers->get('X-User-Name', '');
        $request->attributes->set('user_name', $name !== '' ? rawurldecode($name) : null);

        return $next($request);
    }
}
