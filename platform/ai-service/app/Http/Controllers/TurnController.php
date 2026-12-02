<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Turn\TurnStream;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use App\Models\AiGenSession;
use App\Models\AiGenTurnEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 回合事件流的读端。
 *
 * GET /sessions/{id}/events?after=        轮询：取 id 大于 after 的事件
 * GET /sessions/{id}/events/stream?after= SSE：尾随着推，回合结束后发 end 收尾
 *
 * 写端在队列 worker 里（见 TurnStream）。这里只是每 300ms 看一眼表里有没有新行，
 * 浏览器断开不影响后台；刷新页面带着上次收到的 id 再连一次就能接上。
 */
class TurnController extends Controller
{
    use ResolvesRequestContext;

    /** 一次最多推多少行，避免攒了很久的回合一口气把内存撑爆 */
    private const BATCH = 200;

    public function __construct(private readonly GenerationPresenter $presenter) {}

    public function index(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $after = max(0, (int) $request->query('after', 0));

        TurnStream::healStale($model);
        $model->refresh();

        $events = $this->fetch($model, $after);

        return response()->json([
            'data' => [
                'turn' => TurnStream::present($model),
                'events' => array_map(fn (AiGenTurnEvent $e): array => $e->toFrame(), $events),
                'session' => $this->presenter->session($model),
            ],
        ]);
    }

    public function stream(Request $request, int $session): StreamedResponse
    {
        $model = $this->findSession($request, $session);
        $after = max(0, (int) $request->query('after', 0));

        $response = new StreamedResponse(function () use ($model, $after): void {
            $deadline = time() + 25 * 60;
            $lastPing = time();
            $idleRounds = 0;

            // 一上来就把会话现状推一帧，前端据此决定画哪个回合
            $model->refresh();
            $this->emit('turn', ['turn' => TurnStream::present($model), 'session' => $this->presenter->session($model)]);

            while (time() < $deadline) {
                if (connection_aborted() !== 0) {
                    return;
                }

                $events = $this->fetch($model, $after);

                foreach ($events as $event) {
                    $after = $event->id;
                    $this->emit($event->event, $event->toFrame());
                }

                $model->refresh();

                if ($events === []) {
                    $idleRounds++;

                    // 回合已经结束且没有新行了：收尾。多等两圈是给 worker 写最后几行的时间
                    if (! TurnStream::isRunning($model) && $idleRounds >= 2) {
                        $this->emit('end', ['turn' => TurnStream::present($model), 'session' => $this->presenter->session($model)]);

                        return;
                    }

                    if (TurnStream::healStale($model)) {
                        continue;
                    }
                } else {
                    $idleRounds = 0;
                }

                if (time() - $lastPing >= 5) {
                    echo ": ping\n\n";
                    @ob_flush();
                    flush();
                    $lastPing = time();
                }

                usleep(300_000);
            }

            $this->emit('end', ['turn' => TurnStream::present($model->refresh()), 'timeout' => true]);
        });

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache, no-transform');
        // nginx 默认会把上游响应攒够一块再发，SSE 必须显式关掉
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    /** @return array<int, AiGenTurnEvent> */
    private function fetch(AiGenSession $session, int $after): array
    {
        return AiGenTurnEvent::query()
            ->where('session_id', $session->id)
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get()
            ->all();
    }

    /** 写一帧 SSE 并立刻冲出去，不然内容会攒在 PHP 的输出缓冲里 */
    private function emit(string $event, array $payload): void
    {
        echo 'event: '.$event."\n";
        echo 'data: '.json_encode($payload, JSON_UNESCAPED_UNICODE)."\n\n";

        // @ 是因为在测试里（没有输出缓冲层）ob_flush 会报 notice
        @ob_flush();
        flush();
    }
}
