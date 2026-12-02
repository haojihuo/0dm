<?php

namespace App\Http\Controllers;

use App\Models\WebOfficeFile;
use App\Models\WebOfficeToken;
use App\Models\WebOfficeVersion;
use App\WebOffice\DocumentRegistry;
use App\WebOffice\OfficeType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 业务侧接口（经网关 /api/v1/weboffice/* 透传，带 X-Company-Id / X-User-Id / X-User-Name）。
 *
 *  POST   /documents                 登记一份文档（multipart file 或 url），返回 file_id + 打开用的 token
 *  GET    /documents                 本企业的文档列表
 *  GET    /documents/{file_id}       文档信息 + 版本列表
 *  POST   /documents/{file_id}/token 重新签一个 token（SDK refreshToken / 再次打开）
 *  GET    /documents/{file_id}/download?v=  下载某版本（经网关，带登录态）
 *  DELETE /documents/{file_id}
 *  GET    /config                    前端初始化 SDK 需要的 appId / endpoint / 是否已配置
 */
class DocumentController extends Controller
{
    public function __construct(private readonly DocumentRegistry $registry) {}

    public function config(Request $request): JsonResponse
    {
        $appId = (string) config('weboffice.app_id');

        return response()->json(['data' => [
            'enabled' => $appId !== '' && config('weboffice.app_secret') !== '' && config('weboffice.public_base') !== '',
            'app_id' => $appId,
            'endpoint' => config('weboffice.endpoint'),
            'token_ttl' => (int) config('weboffice.token_ttl'),
            'max_file_mb' => (int) config('weboffice.max_file_mb'),
            'extensions' => OfficeType::extensions(),
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $rows = WebOfficeFile::query()
            ->where('company_id', $this->companyId($request))
            ->orderByDesc('updated_at')
            ->limit(200)
            ->get()
            ->map(fn (WebOfficeFile $f): array => $this->present($f))
            ->values();

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => 'sometimes|nullable|string|max:2000',
            'name' => 'sometimes|nullable|string|max:200',
            'key' => 'sometimes|nullable|string|max:120',
            'source_rev' => 'sometimes|nullable|string|max:120',
            'lock_footer' => 'sometimes|boolean',
            'editable' => 'sometimes|boolean',
            'file' => 'sometimes|file|max:'.((int) config('weboffice.max_file_mb') * 1024),
        ]);
        $companyId = $this->companyId($request);
        $userId = $this->userId($request);
        $key = isset($validated['key']) && $validated['key'] !== '' ? $validated['key'] : null;

        try {
            if ($request->hasFile('file')) {
                $uploaded = $request->file('file');
                $name = (string) ($validated['name'] ?? '') ?: $uploaded->getClientOriginalName();
                $file = $this->registry->registerBytes($companyId, $userId, $name, (string) file_get_contents($uploaded->getRealPath()), 'upload', [], $key, $validated['source_rev'] ?? null, (bool) ($validated['lock_footer'] ?? false));
            } elseif (! empty($validated['url'])) {
                $file = $this->registry->registerFromUrl($companyId, $userId, $validated['url'], $validated['name'] ?? null, $key, $this->forwardHeaders($request));
            } else {
                return response()->json(['message' => '需要 file 或 url'], 422);
            }
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $token = $this->registry->issueToken($file, $userId, $this->userName($request), (bool) ($validated['editable'] ?? true));

        return response()->json(['data' => $this->present($file) + ['token' => $this->presentToken($token)]], 201);
    }

    public function show(Request $request, string $file_id): JsonResponse
    {
        $file = $this->own($request, $file_id);
        $versions = WebOfficeVersion::query()->where('file_id', $file->file_id)->orderByDesc('version')->get()
            ->map(fn (WebOfficeVersion $v): array => [
                'version' => $v->version,
                'size' => $v->size,
                'modifier_id' => $v->modifier_id,
                'is_manual' => $v->is_manual,
                'created_at' => $v->created_at?->toIso8601String(),
            ])->values();

        return response()->json(['data' => $this->present($file) + ['versions' => $versions]]);
    }

    public function token(Request $request, string $file_id): JsonResponse
    {
        $file = $this->own($request, $file_id);
        $editable = filter_var($request->input('editable', true), FILTER_VALIDATE_BOOL);
        $token = $this->registry->issueToken($file, $this->userId($request), $this->userName($request), $editable);

        return response()->json(['data' => $this->present($file) + ['token' => $this->presentToken($token)]]);
    }

    public function download(Request $request, string $file_id): BinaryFileResponse|JsonResponse
    {
        $file = $this->own($request, $file_id);
        $version = (int) $request->query('v', $file->version) ?: $file->version;
        $absolute = $this->registry->versionAbsolutePath($file, $version);
        if ($absolute === null) {
            return response()->json(['message' => '版本不存在'], 404);
        }

        return response()->download($absolute, $file->name, ['Content-Type' => OfficeType::mime($file->name)]);
    }

    public function destroy(Request $request, string $file_id): JsonResponse
    {
        $this->registry->delete($this->own($request, $file_id));

        return response()->json(['data' => ['deleted' => true]]);
    }

    // ------------------------------------------------------------------

    private function own(Request $request, string $fileId): WebOfficeFile
    {
        $file = WebOfficeFile::query()->where('company_id', $this->companyId($request))->where('file_id', $fileId)->first();
        if ($file === null) {
            throw new NotFoundHttpException('文档不存在');
        }

        return $file;
    }

    private function companyId(Request $request): int
    {
        return (int) $request->attributes->get('company_id', 0);
    }

    private function userId(Request $request): int
    {
        return (int) $request->attributes->get('user_id', 0);
    }

    private function userName(Request $request): ?string
    {
        $name = $request->attributes->get('user_name');

        return is_string($name) && $name !== '' ? $name : null;
    }

    /** 服务端去网关拉 /storage/... 时把用户的 Authorization 带过去（受保护的附件也能拉） */
    private function forwardHeaders(Request $request): array
    {
        $auth = (string) $request->headers->get('Authorization', '');

        return $auth !== '' ? ['Authorization' => $auth] : [];
    }

    private function present(WebOfficeFile $f): array
    {
        return [
            'file_id' => $f->file_id,
            'name' => $f->name,
            'office_type' => $f->office_type,
            'office_type_name' => WpsCallbackController::officeTypeName($f->office_type),
            'source_type' => $f->source_type,
            'dedupe_key' => $f->dedupe_key,
            'lock_footer' => (bool) (($f->source ?? [])['lock_footer'] ?? false),
            'version' => $f->version,
            'size' => $f->size,
            'creator_id' => $f->creator_id,
            'modifier_id' => $f->modifier_id,
            'created_at' => $f->created_at?->toIso8601String(),
            'updated_at' => $f->updated_at?->toIso8601String(),
        ];
    }

    private function presentToken(WebOfficeToken $t): array
    {
        return [
            'token' => $t->token,
            'expires_at' => $t->expires_at->toIso8601String(),
            // SDK 的 tokenData.timeout 单位毫秒；留 60s 余量让 refreshToken 先触发
            'timeout_ms' => max(60, (int) config('weboffice.token_ttl') - 60) * 1000,
            'can_edit' => $t->can_edit,
        ];
    }
}
