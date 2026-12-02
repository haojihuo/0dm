<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsSurveys;
use App\Models\Survey;
use App\Survey\CodeGenerator;
use App\Survey\SchemaNormalizer;
use App\Survey\SurveyPresenter;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SurveyController extends Controller
{
    use FindsSurveys;

    public function __construct(
        private readonly SchemaNormalizer $normalizer,
        private readonly CodeGenerator $codes,
    ) {}

    /** 我是谁：等级、能否管全部 */
    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'user_id' => $this->userId($request),
            'user_name' => $request->attributes->get('user_name'),
            'level' => $request->attributes->get('level'),
            'can_manage_all' => $this->isAdmin($request),
            'public_base' => config('survey.public_base'),
            'max_file_mb' => config('survey.max_file_mb'),
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $q = Survey::query()->where('company_id', $this->companyId($request));
        if (! $this->isAdmin($request) || $request->query('scope') === 'mine') {
            $q->where('owner_id', $this->userId($request));
        }
        $status = (string) $request->query('status', '');
        if (in_array($status, Survey::STATUSES, true)) {
            $q->where('status', $status);
        }
        $kw = trim((string) $request->query('keyword', ''));
        if ($kw !== '') {
            $q->where('title', 'like', '%'.addcslashes($kw, '%_\\').'%');
        }
        $perPage = max(1, min(100, (int) $request->query('page_size', 20)));
        $p = $q->orderByDesc('updated_at')->paginate($perPage);

        return response()->json([
            'data' => $p->getCollection()->map(fn (Survey $s) => SurveyPresenter::brief($s, $this->canManage($request, $s)))->values(),
            'meta' => ['total' => $p->total(), 'page' => $p->currentPage(), 'page_size' => $perPage, 'last_page' => $p->lastPage()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'schema' => ['nullable', 'array'],
            'settings' => ['nullable', 'array'],
        ]);
        $schema = is_array($data['schema'] ?? null)
            ? $this->normalizer->normalizeSchema($data['schema'] + ['title' => $data['title'] ?? ($data['schema']['title'] ?? '')])
            : $this->normalizer->blankSchema(trim((string) ($data['title'] ?? '')) ?: '未命名问卷');
        $settings = $this->normalizer->normalizeSettings(is_array($data['settings'] ?? null) ? $data['settings'] : []);

        $survey = Survey::query()->create([
            'company_id' => $this->companyId($request),
            'code' => $this->codes->generate(),
            'title' => $schema['title'],
            'status' => Survey::STATUS_DRAFT,
            'schema' => $schema,
            'settings' => $settings,
            'owner_id' => $this->userId($request),
            'owner_name' => $request->attributes->get('user_name'),
        ]);

        return response()->json(['data' => SurveyPresenter::full($survey, true)], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);

        return response()->json(['data' => SurveyPresenter::full($survey, true)]);
    }

    /** 保存草稿（schema）和 / 或 行为设置（settings）；settings 即时生效，schema 要发布才对外 */
    public function update(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'schema' => ['nullable', 'array'],
            'settings' => ['nullable', 'array'],
        ]);
        if (is_array($data['schema'] ?? null)) {
            $schema = $this->normalizer->normalizeSchema($data['schema']);
            $survey->schema = $schema;
            $survey->title = $schema['title'];
        } elseif (isset($data['title']) && trim($data['title']) !== '') {
            $schema = $survey->schema;
            $schema['title'] = mb_substr(trim($data['title']), 0, 200);
            $survey->schema = $schema;
            $survey->title = $schema['title'];
        }
        if (is_array($data['settings'] ?? null)) {
            $survey->settings = $this->normalizer->normalizeSettings($data['settings']);
        }
        $survey->save();

        return response()->json(['data' => SurveyPresenter::full($survey, true)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $survey->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function copy(Request $request, int $id): JsonResponse
    {
        $src = $this->findManageable($request, $id);
        $schema = $src->schema;
        $schema['title'] = mb_substr($schema['title'].'（副本）', 0, 200);
        $copy = Survey::query()->create([
            'company_id' => $src->company_id,
            'code' => $this->codes->generate(),
            'title' => $schema['title'],
            'status' => Survey::STATUS_DRAFT,
            'schema' => $schema,
            'settings' => $src->settings,
            'owner_id' => $this->userId($request),
            'owner_name' => $request->attributes->get('user_name'),
        ]);

        return response()->json(['data' => SurveyPresenter::full($copy, true)], 201);
    }

    /** 发布：草稿快照为发布版，版本 +1，状态 published */
    public function publish(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $answerable = array_filter($survey->schema['questions'] ?? [], fn ($q) => ! in_array($q['type'], ['section', 'pagebreak'], true));
        if ($answerable === []) {
            throw new HttpException(422, '至少添加一道题目再发布');
        }
        DB::transaction(function () use ($survey): void {
            $survey->published_schema = $survey->schema;
            $survey->published_version = $survey->published_version + 1;
            $survey->status = Survey::STATUS_PUBLISHED;
            $survey->published_at = now();
            $survey->save();
        });

        return response()->json(['data' => SurveyPresenter::full($survey, true)]);
    }

    public function pause(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, Survey::STATUS_PAUSED, [Survey::STATUS_PUBLISHED]);
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, Survey::STATUS_PUBLISHED, [Survey::STATUS_PAUSED, Survey::STATUS_ENDED]);
    }

    public function end(Request $request, int $id): JsonResponse
    {
        return $this->transition($request, $id, Survey::STATUS_ENDED, [Survey::STATUS_PUBLISHED, Survey::STATUS_PAUSED]);
    }

    /** 分享二维码 PNG（内容 = 短链） */
    public function qrcode(Request $request, int $id): Response
    {
        $survey = $this->findManageable($request, $id);
        $size = max(120, min(1024, (int) $request->query('size', 360)));
        $options = new QROptions([
            'version' => QRCode::VERSION_AUTO,
            'eccLevel' => EccLevel::M,
            'outputType' => QROutputInterface::GDIMAGE_PNG,
            'outputBase64' => false,
            'scale' => max(2, (int) floor($size / 33)),
            'addQuietzone' => true,
            'quietzoneSize' => 2,
            'imageTransparent' => false,
        ]);
        $png = (new QRCode($options))->render($survey->shareUrl());

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=300',
            'Content-Disposition' => 'inline; filename="survey-'.$survey->code.'.png"',
        ]);
    }

    /** @param  list<string>  $from */
    private function transition(Request $request, int $id, string $to, array $from): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        if (! in_array($survey->status, $from, true)) {
            throw new HttpException(422, '当前状态不允许该操作');
        }
        if ($to === Survey::STATUS_PUBLISHED && $survey->published_schema === null) {
            throw new HttpException(422, '问卷还没有发布过');
        }
        $survey->status = $to;
        $survey->save();

        return response()->json(['data' => SurveyPresenter::full($survey, true)]);
    }
}
