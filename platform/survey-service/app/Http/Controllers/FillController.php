<?php

namespace App\Http\Controllers;

use App\Models\Survey;
use App\Models\SurveyFile;
use App\Models\SurveyResponse;
use App\Survey\AnswerFormatter;
use App\Survey\AnswerValidator;
use App\Survey\CodeGenerator;
use App\Survey\ExamScorer;
use App\Survey\QuestionType;
use App\Survey\SurveyPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 填写端：公开（survey-public，不鉴权）与需登录（survey/fill，网关鉴权后带租户上下文）两套入口，逻辑同一份。
 */
class FillController extends Controller
{
    public function __construct(private readonly AnswerValidator $validator) {}

    // ---------------- 公开 ----------------

    public function showPublic(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);

        return $this->present($request, $survey, null);
    }

    public function submitPublic(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);
        if ($survey->requiresLogin()) {
            throw new HttpException(401, '该问卷需要登录后填写');
        }

        return $this->submit($request, $survey, null);
    }

    public function uploadPublic(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);
        if ($survey->requiresLogin()) {
            throw new HttpException(401, '该问卷需要登录后填写');
        }

        return $this->upload($request, $survey);
    }

    // ---------------- 需登录（企业成员） ----------------

    public function showAuthed(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);

        return $this->present($request, $survey, $this->actor($request, $survey));
    }

    public function submitAuthed(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);

        return $this->submit($request, $survey, $this->actor($request, $survey));
    }

    public function uploadAuthed(Request $request, string $code): JsonResponse
    {
        $survey = $this->findByCode($code);
        $this->actor($request, $survey);

        return $this->upload($request, $survey);
    }

    // ---------------- 共用 ----------------

    private function findByCode(string $code): Survey
    {
        if (! CodeGenerator::isValid($code)) {
            throw new NotFoundHttpException('问卷不存在');
        }
        $survey = Survey::query()->where('code', $code)->first();
        if ($survey === null) {
            throw new NotFoundHttpException('问卷不存在或已删除');
        }

        return $survey;
    }

    /**
     * 登录填写：必须是问卷所属企业的成员（网关已鉴权；这里只核对企业）。
     *
     * @return array{user_id: int, user_name: ?string}
     */
    private function actor(Request $request, Survey $survey): array
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            throw new HttpException(401, '请先登录');
        }
        if ($companyId !== $survey->company_id) {
            throw new HttpException(403, '该问卷仅限发起企业的成员填写，请切换到对应企业后再试');
        }
        $name = (string) $request->headers->get('X-User-Name', '');

        return ['user_id' => $userId, 'user_name' => $name !== '' ? rawurldecode($name) : null];
    }

    /** @param  array{user_id: int, user_name: ?string}|null  $actor */
    private function present(Request $request, Survey $survey, ?array $actor): JsonResponse
    {
        $state = $survey->openState();
        $needLogin = $survey->requiresLogin() && $actor === null;
        $already = false;
        if ($state['open'] && ! $needLogin) {
            $already = $this->alreadySubmitted($survey, $request, $actor) !== null;
        }

        return response()->json(['data' => [
            'survey' => SurveyPresenter::forFill($survey, $state['open'] && ! $needLogin),
            'state' => [
                'open' => $state['open'] && ! $already,
                'reason' => $already ? 'already' : $state['reason'],
                'message' => $already ? '您已经填写过这份问卷，感谢参与' : $state['message'],
                'requires_login' => $survey->requiresLogin(),
                'logged_in' => $actor !== null,
                'need_login' => $needLogin,
            ],
            'me' => $actor === null ? null : ['user_id' => $actor['user_id'], 'user_name' => $actor['user_name']],
            'limits' => [
                'max_file_mb' => (int) config('survey.max_file_mb'),
            ],
        ]]);
    }

    /** @param  array{user_id: int, user_name: ?string}|null  $actor */
    private function submit(Request $request, Survey $survey, ?array $actor): JsonResponse
    {
        $state = $survey->openState();
        if (! $state['open']) {
            throw new HttpException(409, $state['message'] ?: '问卷当前不可填写');
        }
        if ($survey->requiresLogin() && $actor === null) {
            throw new HttpException(401, '该问卷需要登录后填写');
        }
        if ($this->alreadySubmitted($survey, $request, $actor) !== null) {
            throw new HttpException(409, '您已经填写过这份问卷，感谢参与');
        }

        $rawAnswers = $request->input('answers');
        $rawOthers = $request->input('others');
        $rawAnswers = is_array($rawAnswers) ? $rawAnswers : [];
        $rawOthers = is_array($rawOthers) ? $rawOthers : [];
        $schema = $survey->published_schema ?? [];
        // 只有限时考试才接受「超时自动交卷」：放宽必答，丢弃不合法答案
        $timedOut = ExamScorer::enabled($schema) && (int) ($schema['exam']['timeLimit'] ?? 0) > 0 && $request->boolean('timeout');

        $result = $this->validator->validate($schema, $rawAnswers, $rawOthers, $survey->id, $timedOut);
        $exam = ExamScorer::score($schema, $result['answers']);

        $deviceId = $this->deviceId($request);
        $duration = max(0, min(86400 * 7, (int) $request->input('duration_sec', 0)));
        $startedAt = is_string($request->input('started_at')) && strtotime($request->input('started_at')) !== false
            ? date('Y-m-d H:i:s', strtotime($request->input('started_at')))
            : null;
        $collectMeta = (bool) ($survey->settings['collect_meta'] ?? true);

        $response = DB::transaction(function () use ($survey, $result, $exam, $timedOut, $actor, $deviceId, $duration, $startedAt, $collectMeta, $request): SurveyResponse {
            /** @var Survey $locked */
            $locked = Survey::query()->lockForUpdate()->find($survey->id);
            $max = (int) ($locked->settings['max_responses'] ?? 0);
            if ($max > 0 && $locked->response_count >= $max) {
                throw new HttpException(409, '问卷回收已满，感谢关注');
            }
            $r = SurveyResponse::query()->create([
                'survey_id' => $locked->id,
                'company_id' => $locked->company_id,
                'version' => $locked->published_version,
                'answers' => $result['answers'],
                'others' => $result['others'] === [] ? null : $result['others'],
                'score' => $exam['score'] ?? null,
                'exam_result' => $exam['items'] ?? null,
                'timed_out' => $timedOut,
                'search_text' => $this->searchText($locked->published_schema ?? [], $result['answers'], $result['others']),
                'user_id' => $actor['user_id'] ?? null,
                'user_name' => $actor['user_name'] ?? null,
                'device_id' => $deviceId,
                'ip' => $collectMeta ? $request->ip() : null,
                'ua' => $collectMeta ? mb_substr((string) $request->userAgent(), 0, 500) : null,
                'duration_sec' => $duration,
                'started_at' => $startedAt,
                'submitted_at' => now(),
            ]);
            if ($result['file_ids'] !== []) {
                SurveyFile::query()->where('survey_id', $locked->id)->whereIn('file_id', $result['file_ids'])->update(['response_id' => $r->id]);
            }
            $locked->response_count = $locked->response_count + 1;
            $locked->last_response_at = now();
            $locked->save();

            return $r;
        });

        return response()->json(['data' => [
            'id' => $response->id,
            'submitted_at' => $response->submitted_at->toDateTimeString(),
            'ending' => $schema['ending'] ?? ['message' => '感谢您的参与！'],
            'exam' => ExamScorer::reveal($schema, $result['answers'], $result['others'], $exam),
            'timed_out' => $timedOut,
        ]], 201);
    }

    private function upload(Request $request, Survey $survey): JsonResponse
    {
        $state = $survey->openState();
        if (! $state['open']) {
            throw new HttpException(409, $state['message'] ?: '问卷当前不可填写');
        }
        $qid = (string) $request->input('question_id', '');
        $question = null;
        foreach (($survey->published_schema['questions'] ?? []) as $q) {
            if ($q['id'] === $qid && in_array($q['type'], QuestionType::WITH_FILES, true)) {
                $question = $q;
                break;
            }
        }
        if ($question === null) {
            throw new HttpException(422, '该题不接受文件');
        }
        $isSignature = $question['type'] === QuestionType::SIGNATURE;
        $file = $request->file('file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            throw new HttpException(422, '请选择文件');
        }
        $maxMb = $isSignature ? 2 : min((int) config('survey.max_file_mb'), (int) ($question['props']['maxSizeMb'] ?? 10));
        if ($file->getSize() > $maxMb * 1024 * 1024) {
            throw new HttpException(422, "文件不能超过 {$maxMb}MB");
        }
        $mime = (string) $file->getMimeType();
        if (($isSignature || ($question['props']['accept'] ?? 'any') === 'image') && ! str_starts_with($mime, 'image/')) {
            throw new HttpException(422, '只能上传图片');
        }
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if ($ext === '' || ! preg_match('/^[a-z0-9]{1,8}$/', $ext) || in_array($ext, ['php', 'phtml', 'phar', 'sh', 'exe', 'bat', 'cmd', 'js', 'html', 'htm', 'svg'], true)) {
            $ext = 'bin';
        }
        // 同一 IP 对同一问卷未提交的附件不超过 50 个，防刷
        $pending = SurveyFile::query()->where('survey_id', $survey->id)->whereNull('response_id')->where('ip', $request->ip())->count();
        if ($pending >= 50) {
            throw new HttpException(429, '上传过于频繁');
        }

        $fileId = 'f'.date('ymd').Str::lower(Str::random(16));
        $path = "survey/{$survey->company_id}/{$survey->id}/{$fileId}.{$ext}";
        Storage::disk(config('survey.disk'))->putFileAs(dirname($path), $file, basename($path));

        $row = SurveyFile::query()->create([
            'file_id' => $fileId,
            'survey_id' => $survey->id,
            'company_id' => $survey->company_id,
            'question_id' => $qid,
            'path' => $path,
            'name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'size' => (int) $file->getSize(),
            'mime' => $mime,
            'ip' => $request->ip(),
        ]);

        return response()->json(['data' => [
            'file_id' => $row->file_id,
            'name' => $row->name,
            'size' => $row->size,
            'mime' => $row->mime,
        ]], 201);
    }

    /** @param  array{user_id: int, user_name: ?string}|null  $actor */
    private function alreadySubmitted(Survey $survey, Request $request, ?array $actor): ?SurveyResponse
    {
        $limit = (string) ($survey->settings['limit_per'] ?? 'none');
        $q = $survey->responses();
        switch ($limit) {
            case 'user':
                if ($actor === null) {
                    // 匿名问卷配了按用户限填 → 退化为按设备
                    $d = $this->deviceId($request);

                    return $d === null ? null : $q->where('device_id', $d)->first();
                }

                return $q->where('user_id', $actor['user_id'])->first();
            case 'device':
                $d = $this->deviceId($request);

                return $d === null ? null : $q->where('device_id', $d)->first();
            case 'ip':
                return $q->where('ip', $request->ip())->first();
            default:
                return null;
        }
    }

    /**
     * 文本类答案拼成一段给关键字搜索（JSON 列里中文被转义成 \uXXXX，LIKE 搜不到）。
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $answers
     * @param  array<string, array<string, string>>  $others
     */
    private function searchText(array $schema, array $answers, array $others): ?string
    {
        $parts = [];
        foreach ($schema['questions'] ?? [] as $q) {
            if (! array_key_exists($q['id'], $answers)) {
                continue;
            }
            $t = AnswerFormatter::toText($q, $answers[$q['id']], $others[$q['id']] ?? []);
            if ($t !== '') {
                $parts[] = $t;
            }
        }
        $s = implode(' | ', $parts);

        return $s === '' ? null : mb_substr($s, 0, 4000);
    }

    private function deviceId(Request $request): ?string
    {
        $d = (string) ($request->input('device_id') ?? $request->query('device_id') ?? $request->headers->get('X-Device-Id', ''));
        $d = trim($d);

        return preg_match('/^[A-Za-z0-9_-]{8,64}$/', $d) ? $d : null;
    }
}
