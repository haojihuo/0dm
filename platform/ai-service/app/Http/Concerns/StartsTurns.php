<?php

namespace App\Http\Concerns;

use App\Domain\Generation\Turn\TurnStream;
use App\Models\AiGenSession;
use Illuminate\Http\Request;

/**
 * 「开一个回合、丢给队列、立刻 202」的公共动作。
 *
 * 工作台（studio）的澄清 / 目录 / 对话都这么跑：HTTP 只负责按一下开始，模型调用在
 * worker 里，浏览器去订阅 /events/stream 看过程。老向导（wizard）与带 sync=1 的请求
 * 仍同步执行，行为不变 —— 给老前端留一个版本的过渡期。
 */
trait StartsTurns
{
    /** 这次请求该不该走后台回合 */
    protected function wantsTurn(Request $request, AiGenSession $session): bool
    {
        return $session->isStudio() && ! $request->boolean('sync');
    }

    /**
     * 开回合并派任务。后台已有活着的回合时不再开第二个，只把它回出去（幂等）。
     *
     * @param  callable(AiGenSession, string): void  $dispatch  (session, turnId) → 派任务
     * @return array{turn: array<string, mixed>|null, started: bool}
     */
    protected function startTurn(AiGenSession $session, string $kind, string $label, callable $dispatch): array
    {
        TurnStream::healStale($session);
        $session->refresh();

        if (TurnStream::isRunning($session)) {
            return ['turn' => TurnStream::present($session), 'started' => false];
        }

        $stream = TurnStream::begin($session, $kind, ['label' => $label]);
        $dispatch($session, $stream->id);

        return ['turn' => TurnStream::present($session->refresh()), 'started' => true];
    }
}
