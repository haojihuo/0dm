import { reactive } from 'vue';
import type {
  AiStudioStatusLine,
  AiStudioTurn,
  AiStudioTurnEvent,
} from '@/service/api/ai-studio';
import { fetchStudioEvents, streamStudioEvents } from '@/service/api/ai-studio';

/** 深度思考的一组：专家模式规划目录时每个模块一组，其余情况只有一组（scope 为空串） */
export interface TurnThinkingScope {
  scope: string;
  label: string;
  text: string;
}

/** 正在逐字打印的一段 JSON（目录阶段：专家模式一模块一条） */
export interface TurnJsonStream {
  key: string;
  label: string;
  text: string;
  done: boolean;
  ok: boolean;
  error: string | null;
}

/** 一项（一张表单 / 一个产物）刚刚完成 */
export interface TurnItem {
  stage: string;
  key: string;
  name: string;
  /** form | flow | print | report | batch */
  kind: string;
  ok: boolean;
  at: number;
}

export interface TurnState {
  id: string;
  kind: string;
  label: string;
  status: 'idle' | 'running' | 'done' | 'failed';
  message: string | null;
  statusLines: AiStudioStatusLine[];
  thinking: TurnThinkingScope[];
  json: TurnJsonStream[];
  items: TurnItem[];
  /** 最近一帧 progress 事件的原样载荷（流水线阶段） */
  progress: Record<string, any> | null;
  /** done 事件的载荷：回合干完之后留下的结论（对话回合里是这句话被当成了什么） */
  result: Record<string, any> | null;
  lastEventId: number;
}

export interface TurnHooks {
  /** AI 说了一句话：立刻摆进对话流，不等回合结束 */
  onSay?: (payload: { message_id: number; text: string; [key: string]: unknown }) => void;
  /** 该刷新卡片了（问题卡 / 追问卡 / 目录卡） */
  onCard?: (kind: string, payload: Record<string, any>) => void;
  onItem?: (item: TurnItem) => void;
  onProgress?: (payload: Record<string, any>) => void;
}

function emptyTurn(): TurnState {
  return {
    id: '',
    kind: '',
    label: '',
    status: 'idle',
    message: null,
    statusLines: [],
    thinking: [],
    json: [],
    items: [],
    progress: null,
    result: null,
    lastEventId: 0,
  };
}

/**
 * 回合事件流在浏览器这头的状态机。
 *
 * 服务端把一回合里发生的一切（状态行、深度思考的增量、JSON 逐字、每张表单完成、
 * 说的话）按顺序落成事件；这里按同样的顺序把它们折叠成一份随时能画出来的状态。
 * 刷新页面从 `first_event_id` 重放一遍，得到的状态和一直看着的人看到的一样。
 */
export function useTurn(sessionId: number, hooks: TurnHooks = {}) {
  const turn = reactive<TurnState>(emptyTurn());
  let abortController: AbortController | null = null;

  function reset(next: AiStudioTurn | null) {
    Object.assign(turn, emptyTurn());

    if (!next) return;

    turn.id = next.id;
    turn.kind = next.kind;
    turn.label = next.label;
    turn.status = next.status;
    turn.message = next.message;
  }

  function scopeOf(scope: string | null | undefined, label: string | null | undefined) {
    const key = scope ?? '';
    let entry = turn.thinking.find((s) => s.scope === key);

    if (!entry) {
      entry = { scope: key, label: label ?? '', text: '' };
      turn.thinking.push(entry);
    } else if (label && !entry.label) {
      entry.label = label;
    }

    return entry;
  }

  function apply(event: AiStudioTurnEvent) {
    // 只认当前回合的事件：尾随是按会话的，可能夹着上一回合的尾巴
    if (turn.id && event.turn_id !== turn.id) return;

    turn.lastEventId = Math.max(turn.lastEventId, event.id);
    const p = event.payload ?? {};

    switch (event.event) {
      case 'begin':
        turn.status = 'running';
        if (p.kind) turn.kind = String(p.kind);
        if (p.label) turn.label = String(p.label);
        break;

      case 'status': {
        const key = String(p.key ?? '');
        const state: AiStudioStatusLine['state'] =
          p.state === 'done' || p.state === 'failed' ? p.state : 'running';
        const existing = turn.statusLines.find((l) => l.key === key);

        if (state === 'running') {
          // 新的一行开始跑，前一条还在跑的自动算完成 —— 和服务端的规则一致
          turn.statusLines.forEach((l) => {
            if (l.key !== key && l.state === 'running') l.state = 'done';
          });
        }

        if (existing) {
          existing.text = String(p.text ?? existing.text);
          existing.state = state;
        } else {
          turn.statusLines.push({ key, text: String(p.text ?? ''), state });
        }
        break;
      }

      case 'thinking_delta':
        scopeOf(p.scope, p.label).text += String(p.text ?? '');
        break;

      case 'json_start':
        if (!turn.json.find((j) => j.key === p.key)) {
          turn.json.push({
            key: String(p.key ?? ''),
            label: String(p.label ?? ''),
            text: '',
            done: false,
            ok: true,
            error: null,
          });
        }
        break;

      case 'json_delta': {
        let stream = turn.json.find((j) => j.key === p.key);
        if (!stream) {
          stream = { key: String(p.key ?? ''), label: '', text: '', done: false, ok: true, error: null };
          turn.json.push(stream);
        }
        stream.text += String(p.text ?? '');
        break;
      }

      case 'json_end': {
        const stream = turn.json.find((j) => j.key === p.key);
        if (stream) {
          stream.done = true;
          stream.ok = p.ok !== false;
          stream.error = p.error ?? null;
        }
        break;
      }

      case 'item_done': {
        const item: TurnItem = {
          stage: String(p.stage ?? ''),
          key: String(p.key ?? ''),
          name: String(p.name ?? p.key ?? ''),
          kind: String(p.kind ?? ''),
          ok: p.ok !== false,
          at: Date.now(),
        };
        turn.items.push(item);
        hooks.onItem?.(item);
        break;
      }

      case 'progress':
        turn.progress = p;
        hooks.onProgress?.(p);
        break;

      case 'say':
        hooks.onSay?.(p as { message_id: number; text: string });
        break;

      case 'card':
        hooks.onCard?.(String(p.kind ?? ''), p);
        break;

      case 'done':
        turn.status = 'done';
        turn.result = p;
        turn.statusLines.forEach((l) => {
          l.state = 'done';
        });
        break;

      case 'failed':
        turn.status = 'failed';
        turn.message = String(p.message ?? '生成失败');
        // 老服务端不会把状态行标 failed：这里兜底，别让转圈一直转
        turn.statusLines.forEach((l) => {
          if (l.state === 'running') l.state = 'failed';
        });
        break;

      default:
        break;
    }
  }

  /**
   * 跟着一个回合直到它结束。
   *
   * 从 `first_event_id` 之前开始尾随 —— 不管是刚开的回合还是刷新页面接上的，
   * 都从头重放一遍，状态机算出来的结果一样。SSE 用不了就退回每秒轮询。
   *
   * @returns 结束时的回合；拿不到（超时 / 连接异常）就是 null
   */
  async function follow(next: AiStudioTurn): Promise<AiStudioTurn | null> {
    reset(next);

    let after = Math.max(0, (next.first_event_id || 0) - 1);
    let final: AiStudioTurn | null = null;

    abortController?.abort();
    abortController = new AbortController();
    const { signal } = abortController;

    // 服务端一条 SSE 最多挂 25 分钟；流水线可能跑半小时，到期就从断点再连一次。
    // 连不上（被代理缓冲、网络抖动）退回轮询，别让回合在界面上「消失」
    for (let attempt = 0; attempt < 4 && !signal.aborted; attempt += 1) {
      let streamed = false;
      let ended: AiStudioTurn | null | undefined;

      try {
        // eslint-disable-next-line no-await-in-loop -- 一条连接断了才知道要不要再连
        streamed = await streamStudioEvents(
          sessionId,
          after,
          {
            onTurn: ({ turn: current }) => {
              if (current && current.id === turn.id) {
                turn.status = current.status;
                turn.message = current.message;
              }
            },
            onEvent: (event) => {
              apply(event);
              after = Math.max(after, event.id);
            },
            onEnd: ({ turn: current }) => {
              ended = current;
            },
          },
          signal,
        );
      } catch {
        if (signal.aborted) return null;
        streamed = false;
      }

      if (!streamed) {
        // eslint-disable-next-line no-await-in-loop
        final = await poll(after, signal);
        break;
      }

      const current = ended ?? null;
      const stillRunning = current?.id === turn.id && current?.status === 'running';

      if (!stillRunning) {
        final = current;
        break;
      }
      // 到期但回合还在跑：接着连
    }

    if (final && final.id === turn.id) {
      turn.status = final.status;
      turn.message = final.message;
    } else if (turn.status === 'running' && !signal.aborted) {
      // 服务端始终没给结局，按失败收，别让界面转到天荒地老
      turn.status = 'failed';
      turn.message = turn.message ?? '等待超时，请刷新页面查看结果';
    }

    return final;
  }

  /**
   * 浏览器本地的「假回合」：发布 / 同步这类在网关队列里跑、不写事件流的动作，
   * 也用同一套状态行 + 深度思考的样子呈现。事件只在本地走一遍 apply，不落库。
   */
  function beginLocal(kind: string, label: string) {
    const id = `local-${kind}-${Date.now()}`;
    reset({
      id,
      kind,
      status: 'running',
      stage: '',
      label,
      message: null,
      started_at: null,
      finished_at: null,
      first_event_id: 0,
      last_event_id: 0,
      alive: true,
    });

    let seq = 0;
    const emit = (event: string, payload: Record<string, any>) => {
      seq += 1;
      apply({ id: seq, turn_id: id, seq, event, payload, at: null });
    };

    return {
      status: (key: string, text: string, state: 'running' | 'done' = 'running') =>
        emit('status', { key, text, state }),
      thinking: (text: string) => emit('thinking_delta', { text: `${text}\n\n` }),
      done: () => emit('done', {}),
      fail: (message: string) => emit('failed', { message }),
    };
  }

  async function poll(start: number, signal: AbortSignal): Promise<AiStudioTurn | null> {
    const deadline = Date.now() + 25 * 60 * 1000;
    let after = start;
    let idleRounds = 0;

    while (Date.now() < deadline && !signal.aborted) {
      // eslint-disable-next-line no-await-in-loop -- 就是在等后台
      await new Promise((resolve) => {
        setTimeout(resolve, 1000);
      });

      // eslint-disable-next-line no-await-in-loop
      const page = await fetchStudioEvents(sessionId, after).catch(() => null);
      if (!page) continue;

      page.events.forEach((event) => {
        apply(event);
        after = Math.max(after, event.id);
      });

      const current = page.turn;
      const running = current?.id === turn.id && current?.status === 'running';

      if (page.events.length === 0) {
        idleRounds += 1;
        if (!running && idleRounds >= 2) return current;
      } else {
        idleRounds = 0;
      }
    }

    return null;
  }

  function abort() {
    abortController?.abort();
    abortController = null;
  }

  return { turn, reset, apply, follow, abort, beginLocal };
}
