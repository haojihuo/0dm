<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * AI 微服务透传（overlay 新增文件）：/api/v1/ai-generator/* → ai-service /api/v1/ai/*。
 *
 * 网关在这里只做三件事：鉴权（上游中间件）、把企业/用户上下文放进请求头、搬字节。
 * 发布/同步/权限/专家库全部在 ai-service 内完成；网关不持有任何 AI 业务逻辑。
 *
 * 只转发白名单请求头；客户端自带的 X-Platform-Company / X-Ai-Internal-Token 一律丢弃，
 * 这两个头分别是 ai-service 内部的「平台超管」标记与「内部回环」凭证。
 */
class AiBridgeController extends Controller
{
    private const GENERATE_TIMEOUT = 300;

    private const DEFAULT_TIMEOUT = 60;

    /** SSE：上游尾随循环最长 25 分钟，这里给到 26 分钟让上游先收尾 */
    private const STREAM_TIMEOUT = 26 * 60;

    public function proxy(Request $request, ?string $path = null): Response
    {
        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');
        $url = $this->upstream($request, $path);

        $client = Http::withHeaders($this->headers($request))
            ->acceptJson()
            ->timeout($this->resolveTimeout($path));

        $method = strtoupper($request->method());

        try {
            $response = match ($method) {
                'GET' => $client->get($url),
                'DELETE' => $client->delete($url),
                'POST' => $client->asJson()->post($url, $request->all()),
                'PUT' => $client->asJson()->put($url, $request->all()),
                'PATCH' => $client->asJson()->patch($url, $request->all()),
                default => $client->send($method, $url),
            };
        } catch (ConnectionException) {
            return response()->json(['code' => 'AI_SERVICE_UNREACHABLE', 'message' => 'AI 服务不可达。'], 502);
        }

        $out = response($response->body(), $response->status())
            ->header('Content-Type', $response->header('Content-Type') ?: 'application/json');

        // 文件下载（AI 报告导出 .docx）要把文件名带回去；报告指纹给 WebOffice 在线编辑判断源文件是否变化
        foreach (['Content-Disposition', 'X-Report-Fingerprint'] as $name) {
            $value = $response->header($name);
            if (is_string($value) && $value !== '') {
                $out->header($name, $value);
            }
        }

        return $out;
    }

    public function streamPipeline(Request $request, int $session): StreamedResponse|Response
    {
        return $this->streamEvents($request, "/sessions/{$session}/pipeline/stream", 'POST');
    }

    public function streamTurnEvents(Request $request, int $session): StreamedResponse|Response
    {
        return $this->streamEvents($request, "/sessions/{$session}/events/stream", 'GET');
    }

    /** AI 问数：带 JSON 请求体（question）的 SSE */
    public function streamInsightChat(Request $request, int $session): StreamedResponse|Response
    {
        return $this->streamEvents($request, "/insight/sessions/{$session}/chat/stream", 'POST', $request->all());
    }

    /**
     * @param  array<string, mixed>|null  $payload  POST 时的 JSON 请求体
     */
    private function streamEvents(Request $request, string $path, string $method, ?array $payload = null): StreamedResponse|Response
    {
        $url = $this->upstream($request, $path);

        try {
            $client = Http::withHeaders($this->headers($request) + ['Accept-Encoding' => 'identity'])
                ->withOptions(['stream' => true, 'decode_content' => false])
                ->timeout(self::STREAM_TIMEOUT);

            $upstream = $method === 'GET'
                ? $client->get($url)
                : ($payload === null ? $client->post($url) : $client->asJson()->post($url, $payload));
        } catch (ConnectionException) {
            return response()->json(['code' => 'AI_SERVICE_UNREACHABLE', 'message' => 'AI 服务不可达，本次生成未开始。'], 502);
        }

        if ($upstream->failed()) {
            return response($upstream->body(), $upstream->status())
                ->header('Content-Type', $upstream->header('Content-Type') ?: 'application/json');
        }

        $body = $upstream->toPsrResponse()->getBody();

        ignore_user_abort(false);
        @set_time_limit(0);

        $response = new StreamedResponse(function () use ($body): void {
            if ($body->getMetadata('stream_type') === null) {
                while (! $body->eof()) {
                    $chunk = $body->read(512);
                    if ($chunk !== '') {
                        echo $chunk;
                        @ob_flush();
                        flush();
                    }
                }

                return;
            }

            $resource = $body->detach();
            if (! is_resource($resource)) {
                return;
            }

            stream_set_blocking($resource, false);
            $deadline = time() + self::STREAM_TIMEOUT;

            while (! feof($resource) && time() < $deadline) {
                if (connection_aborted() !== 0) {
                    break;
                }

                $chunk = @fread($resource, 16384);
                if (! is_string($chunk) || $chunk === '') {
                    usleep(80_000);

                    continue;
                }

                echo $chunk;
                @ob_flush();
                flush();
            }

            @fclose($resource);
        });

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache, no-transform');
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    private function upstream(Request $request, string $path): string
    {
        $url = rtrim((string) config('atomic.ai_url'), '/').'/api/v1/ai'.$path;
        $qs = $request->getQueryString();

        return is_string($qs) && $qs !== '' ? $url.'?'.$qs : $url;
    }

    /** @return array<string, string> */
    private function headers(Request $request): array
    {
        $headers = ['Accept' => 'application/json'];

        $authorization = $request->header('Authorization', '');
        if ($authorization !== '' && str_starts_with($authorization, 'Bearer ')) {
            $headers['Authorization'] = $authorization;
        }

        $acceptLanguage = $request->header('Accept-Language');
        if (is_string($acceptLanguage) && $acceptLanguage !== '') {
            $headers['Accept-Language'] = $acceptLanguage;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId > 0) {
            $headers['X-Company-Id'] = (string) $companyId;
        }
        if ($userId > 0) {
            $headers['X-User-Id'] = (string) $userId;
        }

        $username = $request->attributes->get('username');
        if (is_string($username) && $username !== '') {
            $headers['X-User-Name'] = rawurlencode($username);
        }

        $systemId = (int) $request->headers->get('X-System-Id', 0);
        if ($systemId > 0) {
            $headers['X-System-Id'] = (string) $systemId;
        }

        return $headers;
    }

    private function resolveTimeout(string $path): int
    {
        $slowSegments = [
            '/generate', '/clarify', '/outline', '/fields', '/relations', '/artifacts', '/repair', '/compile',
            '/pipeline', '/modify', '/chat', '/proposals', '/demo-data', '/events', '/publish', '/sync', '/import',
            '/insight',
        ];

        foreach ($slowSegments as $segment) {
            if (str_contains($path, $segment)) {
                return self::GENERATE_TIMEOUT;
            }
        }

        return self::DEFAULT_TIMEOUT;
    }
}
