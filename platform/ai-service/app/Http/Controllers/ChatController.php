<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\SessionService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Concerns\StartsTurns;
use App\Http\Presenters\GenerationPresenter;
use App\Jobs\RunChatJob;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 工作台对话的统一入口，以及方案卡片上的几个按钮。
 *
 * POST /sessions/{id}/chat                      { text, selection? }
 * GET  /sessions/{id}/proposals/pending
 * POST /sessions/{id}/proposals/{pid}/answer    { answers: {qid: 选项} }
 * POST /sessions/{id}/proposals/{pid}/refine    { text }
 * POST /sessions/{id}/proposals/{pid}/accept
 * POST /sessions/{id}/proposals/{pid}/reject
 *
 * 返回里的 kind 告诉前端这一轮发生了什么：edit（已直接改，看 resume_stage 决定要不要推流水线）、
 * proposal（出了方案卡片，等用户决定）、question / clarify（只是一句话）、accepted（方案已执行）。
 */
class ChatController extends Controller
{
    use ResolvesRequestContext, StartsTurns;

    private const SELECTION_RULES = [
        'selection' => ['sometimes', 'nullable', 'array'],
        'selection.kind' => ['sometimes', 'string', 'in:field,flow_node,flow_branch,column,print,data_flow'],
        'selection.formKey' => ['sometimes', 'nullable', 'string', 'max:64'],
        'selection.flowCode' => ['sometimes', 'nullable', 'string', 'max:64'],
        'selection.ids' => ['sometimes', 'array'],
        'selection.ids.*' => ['string', 'max:128'],
    ];

    public function __construct(
        private readonly ChatService $chat,
        private readonly ProposalService $proposals,
        private readonly GenerationPresenter $presenter,
        private readonly SessionService $sessions,
    ) {}

    public function chat(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        $data = $request->validate([
            'text' => ['required', 'string', 'min:1', 'max:4000'],
        ] + self::SELECTION_RULES);

        $text = trim($data['text']);
        $selection = is_array($data['selection'] ?? null) ? $data['selection'] : [];
        $userId = $this->userId($request);

        if ($this->wantsTurn($request, $model)) {
            return $this->startChatTurn($model, $userId, RunChatJob::ACTION_CHAT, $text, $selection);
        }

        $result = $this->chat->chat($model, $text, $selection, $userId);

        return $this->respond($model, $result);
    }

    /**
     * 开一个对话回合：先把用户这句话落成消息（排在状态行 / 思考之前，浏览器也能
     * 立刻画出来），再派任务、回 202。worker 里业务服务会复用这条消息，不会记两遍。
     *
     * @param  array<string, mixed>  $selection
     * @param  array<string, string>  $answers
     */
    private function startChatTurn(
        AiGenSession $model,
        ?int $userId,
        string $action,
        string $text,
        array $selection,
        ?AiGenProposal $proposal = null,
        array $answers = [],
    ): JsonResponse {
        if (! $model->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        $label = match ($action) {
            RunChatJob::ACTION_ANSWER => '正在按您的选择调整方案',
            RunChatJob::ACTION_REFINE => '正在按您的意见改进方案',
            default => '正在理解您的要求',
        };

        $started = $this->startTurn($model, 'chat', $label, function (AiGenSession $session, string $turnId) use ($userId, $action, $text, $selection, $proposal, $answers): void {
            if ($text !== '') {
                // 开回合之后再落消息：消息 id 要挂到回合元信息上
                $message = $this->sessions->recordUserSay($session, $session->stage, $text, $selection);
                $turn = $session->turn_json;
                $turn['meta']['user_message_id'] = $message->id;
                $session->forceFill(['turn_json' => $turn])->save();
            }

            RunChatJob::dispatch($session->id, $userId, $action, $text, $selection, $proposal?->id, $answers);
        });

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'turn' => $started['turn'],
                'started' => $started['started'],
            ],
        ], 202);
    }

    public function pending(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $pending = $this->proposals->pending($model);

        return response()->json(['data' => $pending ? $this->presenter->proposal($pending) : null]);
    }

    public function answer(Request $request, int $session, int $proposal): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $target = $this->findProposal($model, $proposal);

        $data = $request->validate([
            'answers' => ['required', 'array', 'min:1'],
            'answers.*' => ['string', 'max:500'],
        ]);

        if ($this->wantsTurn($request, $model)) {
            return $this->startChatTurn($model, $this->userId($request), RunChatJob::ACTION_ANSWER, '', [], $target, $data['answers']);
        }

        $next = $this->proposals->answer($target, $data['answers'], $this->userId($request));

        return $this->respond($model, [
            'kind' => 'proposal',
            'intent' => ['kind' => 'answer_proposal', 'source' => 'rules'],
            'reply' => (string) ($next->analysis_json['analysis'] ?? ''),
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => $next,
        ]);
    }

    public function refine(Request $request, int $session, int $proposal): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $target = $this->findProposal($model, $proposal);

        $data = $request->validate(['text' => ['required', 'string', 'min:1', 'max:4000']]);

        if ($this->wantsTurn($request, $model)) {
            return $this->startChatTurn($model, $this->userId($request), RunChatJob::ACTION_REFINE, trim($data['text']), [], $target);
        }

        $next = $this->proposals->refine($target, trim($data['text']), $this->userId($request));

        return $this->respond($model, [
            'kind' => 'proposal',
            'intent' => ['kind' => 'refine_proposal', 'source' => 'rules'],
            'reply' => (string) ($next->analysis_json['analysis'] ?? ''),
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => $next,
        ]);
    }

    public function accept(Request $request, int $session, int $proposal): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $target = $this->findProposal($model, $proposal);

        $result = $this->proposals->accept($target, $this->userId($request));

        return $this->respond($model, $this->chat->acceptedPayload($result));
    }

    public function reject(Request $request, int $session, int $proposal): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $target = $this->findProposal($model, $proposal);

        $rejected = $this->proposals->reject($target);

        return $this->respond($model, [
            'kind' => 'rejected',
            'intent' => ['kind' => 'reject_proposal', 'source' => 'rules'],
            'reply' => '好的，这版方案先放下。想改什么随时说。',
            'ops' => [],
            'notes' => [],
            'needs_clarification' => false,
            'resume_stage' => null,
            'blueprint_id' => null,
            'version' => null,
            'proposal' => $rejected,
        ]);
    }

    private function findProposal(AiGenSession $session, int $id): AiGenProposal
    {
        $proposal = AiGenProposal::query()->where('session_id', $session->id)->find($id);

        if ($proposal === null) {
            throw new NotFoundHttpException('方案不存在。');
        }

        return $proposal;
    }

    private function respond(AiGenSession $session, array $result): JsonResponse
    {
        $proposal = $result['proposal'] ?? null;

        return response()->json([
            'data' => [
                'kind' => $result['kind'],
                'intent' => $result['intent'] ?? null,
                'session' => $this->presenter->session($session->refresh()),
                'reply' => $result['reply'],
                'ops' => $result['ops'],
                'notes' => $result['notes'],
                'needs_clarification' => $result['needs_clarification'],
                'resume_stage' => $result['resume_stage'],
                'blueprint_id' => $result['blueprint_id'],
                'version' => $result['version'],
                'proposal' => $proposal instanceof AiGenProposal ? $this->presenter->proposal($proposal) : null,
                'rejected' => $result['rejected'] ?? [],
            ],
        ]);
    }
}
