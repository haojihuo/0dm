<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /admin/*：只给运维排障用。必须带 X-Internal-Token == BRIDGE_INTERNAL_TOKEN（nginx 反代过来的公网请求没有这个口令进不来）。
 */
class RequireInternalToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('bridge.internal_token', '');
        $given = (string) $request->header('X-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['ok' => false, 'code' => 'FORBIDDEN', 'message' => '仅限内部调用'], 403);
        }

        return $next($request);
    }
}
