<?php

namespace App\Http\Middleware;

use App\WebOffice\WpsSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 校验 WebOffice 集群打过来的回调请求（WPS-2 签名 + X-App-Id + Date 新鲜度）。
 */
class VerifyWpsSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('weboffice.signature_enabled')) {
            return $next($request);
        }

        $signer = new WpsSignature((string) config('weboffice.app_id'), (string) config('weboffice.app_secret'));
        $date = (string) $request->headers->get('Date', '');
        $pathWithQuery = '/'.ltrim($request->getRequestUri(), '/');
        $path = '/'.ltrim((string) parse_url($pathWithQuery, PHP_URL_PATH), '/');

        // WPS 按它请求的完整 URI 算 md5，含回调地址里的前缀（5174 的 /wps）。前缀来自反代头或 public_base 的路径部分
        $paths = [$path];
        $pathsWithQuery = [$pathWithQuery];
        foreach ($this->prefixes($request) as $prefix) {
            $paths[] = $prefix.$path;
            $pathsWithQuery[] = $prefix.$pathWithQuery;
        }

        $error = $signer->verify(
            (string) $request->headers->get('Authorization', ''),
            (string) $request->headers->get('Content-Md5', ''),
            (string) $request->headers->get('Content-Type', ''),
            $date,
            (string) $request->getContent(),
            $paths,
            $pathsWithQuery,
        );

        if ($error === null && ! WpsSignature::dateFresh($date, (int) config('weboffice.signature_skew'))) {
            $error = 'date_stale';
        }
        $appIdHeader = (string) $request->headers->get('X-App-Id', '');
        if ($error === null && $appIdHeader !== '' && $appIdHeader !== $signer->appId()) {
            $error = 'x_app_id_mismatch';
        }

        if ($error !== null) {
            Log::warning('weboffice.callback.rejected', [
                'reason' => $error,
                'path' => $path,
                'date' => $date,
                'server_now' => gmdate('D, d M Y H:i:s').' GMT',
                'request_id' => $request->headers->get('X-Request-Id'),
            ]);

            return response()->json(['code' => 40100, 'message' => 'signature invalid: '.$error], 401);
        }

        return $next($request);
    }

    /** @return string[] 可能的 URI 前缀（不带尾斜杠），如 ['/wps'] */
    private function prefixes(Request $request): array
    {
        $out = [];
        $forwarded = trim((string) $request->headers->get('X-Forwarded-Prefix', ''));
        if ($forwarded !== '' && $forwarded !== '/') {
            $out[] = '/'.trim($forwarded, '/');
        }
        $basePath = (string) parse_url((string) config('weboffice.public_base'), PHP_URL_PATH);
        $basePath = rtrim($basePath, '/');
        if ($basePath !== '' && $basePath !== '/') {
            $out[] = $basePath;
        }

        return array_values(array_unique($out));
    }
}
