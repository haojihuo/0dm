import { computed, reactive, ref, shallowRef } from 'vue';
import { ElMessage, ElNotification } from 'element-plus';
import { resolveAiError } from '@/service/api/ai-generator';
import type {
  AiStudioChatOutcome,
  AiStudioChatStart,
  AiStudioMessage,
  AiStudioPipelineProgress,
  AiStudioProposal,
  AiStudioSelection,
  AiStudioSession,
  AiStudioSyncRun,
  AiStudioTurn,
  AiStudioTurnStart,
  AiStudioView,
} from '@/service/api/ai-studio';
import { useTurn } from './use-turn';
import type { TurnItem } from './use-turn';
import {
  acceptStudioProposal,
  adoptStudioRecommended,
  answerStudioClarify,
  answerStudioProposal,
  autofixStudioPipeline,
  chatStudio,
  chooseStudioExpert,
  confirmStudioStage,
  fetchStudioMessages,
  fetchStudioPendingProposal,
  fetchStudioPipelineStatus,
  fetchStudioPublishStatus,
  fetchStudioView,
  fillStudioMissing,
  generateStudioClarify,
  generateStudioOutline,
  isTurnStart,
  publishStudio,
  rejectStudioProposal,
  revertStudio,
  seedStudioDemoData,
  clearStudioDemoData,
  fetchStudioDemoSummary,
  aiErrorCode,
  type AiStudioDemoSummary,
  startStudioPipeline,
  stopStudioPipeline,
  streamStudioPipeline,
  syncStudio,
} from '@/service/api/ai-studio';
import { broadcastSystemAppChanged } from '@/utils/system-app-channel';

/** 工作台当下在干什么。用它驱动界面，而不是让每个按钮各自判断一堆 phase */
export type StudioActivity =
  | 'idle'
  | 'loading'
  | 'clarifying'
  | 'outlining'
  | 'running'
  | 'modifying'
  | 'thinking'
  | 'applying'
  | 'publishing'
  | 'syncing'
  | 'routing'
  | 'filling';

const ACTIVITY_LABELS: Record<StudioActivity, string> = {
  idle: '',
  loading: '正在载入',
  clarifying: '正在理解需求',
  outlining: '正在规划目录',
  running: '正在生成',
  modifying: '正在修改',
  // 发出去之前不知道 AI 会直接改还是先出方案，所以这里不说「修改」
  thinking: '正在理解你的要求',
  applying: '正在按方案执行',
  publishing: '正在发布到系统',
  syncing: '正在同步改动',
  routing: '正在换专家',
  filling: '专家正在补齐',
};

/** 一个回合在跑时界面算哪种忙 */
const TURN_ACTIVITY: Record<string, StudioActivity> = {
  clarify: 'clarifying',
  review: 'clarifying',
  outline: 'outlining',
  chat: 'thinking',
  proposal: 'thinking',
  pipeline: 'running',
};

/** 流水线各阶段在进度条上的说法，比后端的阶段名更接近用户视角 */
const STAGE_PROGRESS: Record<string, string> = {
  fields: '正在设计表单字段',
  relations: '正在打通表单之间的关联',
  artifacts: '正在配置审批流与打印模板',
  precheck: '正在自检',
  import: '准备就绪',
  done: '已完成',
};

/**
 * 工作台的全部状态与动作。
 *
 * 集中在一个 composable 里，是因为这一页所有交互最终都收敛到同一件事上：
 * 「拿到一份新蓝图，重画画布」。分散到各个组件里，每个组件都要自己记一遍
 * busy、自己刷新一次视图，很快就会出现画布和对话不同步的情况。
 */
export function useStudio(sessionId: number) {
  const view = shallowRef<AiStudioView | null>(null);
  const messages = ref<AiStudioMessage[]>([]);
  /** 桌上那份待用户决定的方案。没有就是 null */
  const proposal = ref<AiStudioProposal | null>(null);
  /** 后台流水线的进度，给等待页画阶段列表 */
  const pipelineProgress = ref<AiStudioPipelineProgress | null>(null);
  const activity = ref<StudioActivity>('idle');
  /** 流水线跑到哪一步了，给进度条用 */
  const progressText = ref('');
  const loadError = ref('');

  /**
   * 最近一次同步没能落地的部分，给「变更预览」弹窗用。
   *
   * 只在出错时才填：顺利的同步走一条不打断人的通知。只留最近一次 —— 用户关心
   * 的是「我刚才那句话落地了没有」，更早的改动在版本历史里查更合适。
   */
  const lastSync = ref<{ changes: string[]; errors: string[] } | null>(null);

  /**
   * 用户按了「停止生成」。
   *
   * 停的办法是 abort 掉那个 SSE 请求 —— 服务端在下一段开始前发现连接断了就
   * 收手。这个 ref 只是为了让退回轮询的那条路也能停。
   */
  const stopping = ref(false);
  let pipelineAbort: AbortController | null = null;

  /** 用户在画布上点中的东西 */
  const selection = reactive<{
    kind: AiStudioSelection['kind'] | null;
    formKey: string;
    /** 只有 kind='data_flow' 会用到：数据流不挂在某一张表单上，按版式 code 定位 */
    flowCode: string;
    ids: string[];
  }>({ kind: null, formKey: '', flowCode: '', ids: [] });

  const session = computed<AiStudioSession | null>(() => view.value?.session ?? null);
  const busy = computed(() => activity.value !== 'idle');

  /**
   * 最近一次「某一项完成」，给画布做揭示动画和自动跳转用。
   * 用 ref 而不是事件：刷新页面重放时也会走到这里，画布只认最新的那一项。
   */
  const lastItem = ref<TurnItem | null>(null);

  /**
   * 当前回合的直播状态（状态行 / 深度思考 / 逐字 JSON）。
   *
   * AI 中途说的话立刻摆进对话流；卡片事件（问题卡 / 目录卡）到了就刷一次视图，
   * 不等整个回合结束 —— 目录出来之后模型还要说一句收尾的话，那几秒里用户
   * 已经可以看目录了。
   */
  const turnState = useTurn(sessionId, {
    onSay: (payload) => {
      if (messages.value.some((m) => m.id === payload.message_id)) return;

      messages.value = [
        ...messages.value,
        {
          id: payload.message_id,
          stage: session.value?.stage ?? 'clarify',
          role: 'system',
          kind: 'say',
          payload,
          content: payload.text,
          repair_round: 0,
          blueprint_id: null,
          selection: null,
          ops: null,
          created_at: new Date().toISOString(),
        } as AiStudioMessage,
      ];
    },
    onCard: () => {
      scheduleRefresh();
    },
    onItem: (item) => {
      lastItem.value = item;
      // 每完成一项就把蓝图拉一次：用户看着表单一张张长出来
      scheduleRefresh();
    },
    onProgress: (payload) => {
      if (payload && Array.isArray(payload.stages)) {
        applyProgress(payload as AiStudioPipelineProgress);
      }
    },
  });
  const { turn } = turnState;

  /** 回合跑着的时候用它最新的那条状态行当标题，比固定文案贴近正在发生的事 */
  const activityLabel = computed(() => {
    if (turn.status === 'running') {
      const running = [...turn.statusLines].reverse().find((l) => l.state === 'running');
      if (running) return running.text;
      if (turn.label) return turn.label;
    }
    return ACTIVITY_LABELS[activity.value];
  });

  const phase = computed(() => session.value?.phase ?? 'drafting');
  const published = computed(() => (session.value?.target_system_app_id ?? 0) > 0);
  const hasUnpublishedChanges = computed(() => session.value?.has_unpublished_changes === true);

  /** 系统已发布但还差几张报表。有值时界面上会多一个「补齐报表」的入口 */
  const publishGap = computed(() => session.value?.publish_gap ?? null);

  /** 能不能下达修改指令：后端已经算过一遍，前端别再算第二套规则 */
  const canModify = computed(() => session.value?.can_modify === true && !busy.value);

  const expert = computed(() => session.value?.expert ?? null);

  /** 目录确认之后就换不了专家了：字段基线、审批骨架、完整度规则全长在当前模块上 */
  const canSwitchExpert = computed(
    () => !busy.value && (session.value?.stage === 'intent' || session.value?.stage === 'clarify'),
  );

  const completeness = computed(() => session.value?.completeness ?? null);
  const missingItems = computed(() => completeness.value?.missing ?? []);

  /**
   * 失败时把错误弹出来并把 activity 复位。
   *
   * 每个动作都要这三行，漏掉一次的后果是界面永远卡在「正在生成」，
   * 用户只能刷新页面，所以统一包起来。
   */
  async function guard<T>(next: StudioActivity, fallback: string, work: () => Promise<T>) {
    if (busy.value) return null;

    activity.value = next;
    try {
      return await work();
    } catch (error) {
      ElMessage.error(resolveAiError(error, fallback));
      return null;
    } finally {
      activity.value = 'idle';
      progressText.value = '';
    }
  }

  async function refresh() {
    view.value = await fetchStudioView(sessionId);
    // 会话上带着后台进度；没在订阅时也把它画出来（刷新页面那一刻）
    if (view.value?.session?.progress) pipelineProgress.value = view.value.session.progress;
  }

  /**
   * 合并短时间内的多次刷新。
   *
   * 几十张表单并发生成，完成事件可能几百毫秒内来好几个；每个都拉一次整份视图
   * 既浪费也会让画布抖。攒 600ms 拉一次；正在拉的时候来了新的，拉完再补一次。
   */
  let refreshTimer: number | undefined;
  let refreshing = false;
  let refreshAgain = false;

  function scheduleRefresh() {
    if (refreshTimer !== undefined) return;

    refreshTimer = window.setTimeout(async () => {
      refreshTimer = undefined;

      if (refreshing) {
        refreshAgain = true;
        return;
      }

      refreshing = true;
      try {
        await refresh();
      } catch {
        // 下一次事件会再拉
      } finally {
        refreshing = false;
        if (refreshAgain) {
          refreshAgain = false;
          scheduleRefresh();
        }
      }
    }, 600);
  }

  async function refreshMessages() {
    messages.value = await fetchStudioMessages(sessionId);
  }

  async function refreshProposal() {
    proposal.value = await fetchStudioPendingProposal(sessionId);
  }

  async function reloadAll() {
    await Promise.all([refresh(), refreshMessages(), refreshProposal()]);
  }

  // ---------- 回合 ----------

  /**
   * 跟着一个回合跑到头，然后把结果刷出来。
   *
   * 回合失败就抛出去，让 guard 弹红条。接口回 202 但 `turn` 是空的（旧服务端 /
   * sync 模式）就当同步调用处理，直接刷新。
   */
  async function followTurn(
    next: AiStudioTurn | null | undefined,
  ): Promise<{ turn: AiStudioTurn | null; result: Record<string, any> | null }> {
    if (!next || next.status !== 'running') {
      await reloadAll();
      return { turn: next ?? null, result: null };
    }

    const final = await turnState.follow(next);
    const failed = final?.status === 'failed' || (final === null && turn.status === 'failed');
    const reason = final?.message || turn.message || '生成失败';
    // done 事件的载荷在 reset 之前先拿走
    const result = turn.result;

    await reloadAll();
    // 落库的状态行 / 深度思考已经随消息列表回来了，直播区同一帧退场，不会闪两份
    turnState.reset(null);

    if (failed) throw new Error(reason);

    return { turn: final, result };
  }

  /** 开了回合的接口（202）统一这么收 */
  async function runTurn<T extends AiStudioTurnStart>(
    next: StudioActivity,
    fallback: string,
    start: () => Promise<T>,
  ) {
    return guard(next, fallback, async () => {
      const accepted = await start();
      await followTurn(accepted.turn);
      return accepted;
    });
  }

  /** 刷新页面回来时，后台回合还在跑就接着看 */
  async function resumeTurn(current: AiStudioSession) {
    const running = current.turn;
    if (!running || running.status !== 'running' || !running.alive) return false;

    await guard(TURN_ACTIVITY[running.kind] ?? 'modifying', '载入工作台失败', async () => {
      await followTurn(running);
      return true;
    });

    return true;
  }

  // ---------- 初次进入 ----------

  /**
   * 进入工作台。
   *
   * 新建完就跳过来的会话还停在 intent 阶段，什么都没有，这时候直接把第一轮
   * 需求拆解跑掉 —— 用户已经在弹窗里把需求说清楚了，再让他点一次「开始生成」
   * 是多余的一步。刷新页面重进时不会重复跑，因为那时已经有蓝图了。
   */
  async function bootstrap() {
    activity.value = 'loading';
    try {
      await reloadAll();
      loadError.value = '';
    } catch (error) {
      loadError.value = resolveAiError(error, '载入工作台失败');
      activity.value = 'idle';
      return;
    }
    activity.value = 'idle';

    const current = session.value;
    if (!current) return;

    if (current.stage === 'intent') {
      await runClarify();
      return;
    }

    // 刷新页面时接上没跑完的流水线：后台还在跑就只是订阅，不会再起一条；
    // 后台已经失联的话服务端在读接口里就把会话放出来了，这里看到的不会是 alive。
    // 不能只看 phase：目录刚确认、字段还在生成的那几分钟里相位可能还是 outlined，
    // 以 progress.alive / 流水线回合为准
    const pipelineTurn = current.turn?.kind === 'pipeline' && current.turn.status === 'running' && current.turn.alive;

    if (pipelineTurn || current.progress?.alive || current.phase === 'generating') {
      await runPipeline();
      return;
    }

    // 其他后台回合（理解需求 / 复核 / 规划目录 / 对话）还在跑：从头回放接着看
    if (await resumeTurn(current)) {
      // 回合跑完可能把会话带到了下一步（例如方案执行完接着重跑字段）
      const after = session.value;
      const pipelineNext = after?.turn?.kind === 'pipeline' && after.turn.status === 'running' && after.turn.alive;
      if (after && (pipelineNext || after.progress?.alive || after.phase === 'generating')) await runPipeline();
      return;
    }

    // 不是流水线，但会话在忙（一句修改指令 / 按方案执行还在服务端跑）：
    // 刷新回来别装作没事，等它跑完再把结果摆出来
    if (current.is_busy) {
      await waitUntilIdle();
      return;
    }

    // 发布 / 同步在网关队列里跑，刷新页面回来时接着等它跑完
    await resumePendingRun();
  }

  /**
   * 等一个同步执行的动作（修改 / 按方案执行 / 补齐）在服务端跑完。
   *
   * 这类动作是一次 HTTP 请求跑到底的，刷新页面只是浏览器这头断了，服务端照跑。
   * 这里每两秒读一次会话，status 不再是 generating 就把消息和画布刷出来。
   */
  async function waitUntilIdle() {
    const stage = session.value?.stage;
    const label: StudioActivity = stage === 'clarify' || stage === 'intent'
      ? 'clarifying'
      : stage === 'outline'
        ? 'outlining'
        : 'modifying';

    await guard(label, '载入工作台失败', async () => {
      const deadline = Date.now() + 10 * 60 * 1000;

      while (Date.now() < deadline) {
        // eslint-disable-next-line no-await-in-loop -- 就是在等服务端
        await new Promise((resolve) => {
          setTimeout(resolve, 2000);
        });

        // eslint-disable-next-line no-await-in-loop
        await refresh();

        const now = session.value;
        if (!now?.is_busy) break;

        // 等的过程中后台起了流水线（例如方案执行完接着重跑字段），换成订阅它
        if (now.progress?.alive) {
          activity.value = 'idle';
          await runPipeline();
          return true;
        }
      }

      await reloadAll();
      return true;
    });
  }

  async function resumePendingRun() {
    let status: Awaited<ReturnType<typeof fetchStudioPublishStatus>> | null = null;

    try {
      status = await fetchStudioPublishStatus(sessionId);
    } catch {
      return;
    }

    const run = status?.run;

    if (run && !run.finished) {
      const isSync = run.kind === 'sync';
      await guard(isSync ? 'syncing' : 'publishing', isSync ? '同步失败' : '发布失败', async () => {
        await waitForRun(run.id, isSync ? '正在同步' : '正在发布');
        await reloadAll();
        return true;
      });

      announce();
    }

    // 演示数据那一趟是另一条记录：刷新回来时若还在跑，也接着等
    const demo = (await fetchStudioPublishStatus(sessionId, 'demo').catch(() => null))?.run ?? null;

    if (demo && !demo.finished) {
      const result = await guard('publishing', '生成演示数据失败', async () => ({
        demo: await waitForDemoRun(demo.id - 1),
      }));

      if (result) reportDemoRun(result.demo);
    }
  }

  // ---------- 专家 ----------

  /**
   * 换一位专家，并立刻重新追问一轮。
   *
   * 不重新追问是没意义的：换专家的全部价值就在于换一套问题库和模块蓝本，
   * 留着上一位专家问出来的答案，等于换了招牌没换人。
   */
  async function chooseExpert(expertId: number | null) {
    const ok = await guard('routing', '换专家失败', async () => {
      await chooseStudioExpert(sessionId, expertId);
      await refresh();
      return true;
    });

    if (ok) await runClarify();
  }

  // ---------- 第一道确认：需求 ----------

  async function runClarify(supplement?: string) {
    const result = await runTurn('clarifying', '理解需求失败', () =>
      generateStudioClarify(sessionId, supplement),
    );

    return result !== null;
  }

  /**
   * 确认需求。
   *
   * 服务端先复核一遍答案：需求明确就在同一个回合里接着规划目录；还有不清楚的
   * 地方就出一张追问卡，用户答完再点一次确认。两种结果都在回合的事件流里直播，
   * 这里只管跟到头 —— 回合跑完以后要么目录卡出来了，要么追问卡出来了。
   *
   * 老服务端（没有回合）回的是 200 且没有 turn：那就按旧流程手动去规划目录。
   */
  async function confirmClarify(input: {
    selected_module_keys: string[];
    answers: Record<string, string[]>;
  }) {
    const accepted = await runTurn('clarifying', '确认需求失败', () =>
      answerStudioClarify(sessionId, { ...input, confirm: true }),
    );

    if (!accepted) return;

    if (!accepted.turn && session.value?.stage === 'outline' && !view.value?.columns.length) {
      await runOutline();
    }
  }

  /**
   * 全部采用专家的推荐答案。
   *
   * `confirm` 为真时顺带确认需求并直接去复核、规划目录 —— 用户点「就按你说的办」
   * 的意思显然不是「填好答案再让我看一眼」。
   */
  async function adoptRecommended(confirm: boolean) {
    const accepted = await runTurn('clarifying', '采用推荐答案失败', () =>
      adoptStudioRecommended(sessionId, confirm),
    );

    if (!accepted || !confirm) return;

    if (!accepted.turn && session.value?.stage === 'outline' && !view.value?.columns.length) {
      await runOutline();
    }
  }

  /** 再让专家追问一轮。轮数上限由后端把关，到顶了 can_ask_again 就是 false */
  async function askAgain(supplement?: string) {
    await runClarify(supplement);
  }

  // ---------- 第二道确认：目录 ----------

  async function runOutline() {
    await runTurn('outlining', '规划目录失败', () => generateStudioOutline(sessionId));
  }

  /**
   * 确认目录，之后整条流水线自己跑完。
   *
   * 这是用户在工作台里的最后一次「确认」，后面的字段、关联、审批流、打印、
   * 自检都不再打断他。
   */
  async function confirmOutline() {
    const ok = await guard('outlining', '确认目录失败', async () => {
      await confirmStudioStage(sessionId);
      await refresh();
      return true;
    });

    if (!ok) return;

    await runPipeline();
  }

  // ---------- 自动流水线 ----------

  /**
   * 一直往前推到跑完。
   *
   * 优先走 SSE：服务端连着跑，进度实时推过来。链路被缓冲或不支持时退回轮询
   * ——「进度条不动」和「根本生不出来」是两件事，不该因为前者毁掉后者。
   *
   * 这里不用 guard：失败之后必须把会话重新取一遍。服务端在跑不动的时候会把
   * 相位放回一个用户能操作的位置（退回目录确认，或者落到待修正），前端不刷
   * 就还停在「生成中」，界面上一个能点的东西都没有。
   */
  async function runPipeline() {
    if (busy.value) return;

    activity.value = 'running';
    stopping.value = false;

    try {
      progressText.value = STAGE_PROGRESS[session.value?.stage ?? ''] ?? '正在生成';

      // 先把活派到后台（已经在跑就只是拿一下当前进度），再订阅进度。
      // 刷新页面重进时也走这里：start 是幂等的，不会再起第二条流水线
      const started = await startStudioPipeline(sessionId);
      applyProgress(started.progress);

      if (started.done && started.progress?.status !== 'queued') {
        await reloadAll();
      } else if (!(await followPipelineTurn(started.session))) {
        // 老服务端没有回合：退回只看进度的那条链路
        if (!(await streamPipeline())) await pollPipeline();
      }
    } catch (error) {
      await reloadAll().catch(() => {});

      // 会话自己退回了目录确认那一步：界面已经把确认卡摆出来了，
      // 再补一条红色报错只会让用户以为出了两件事
      if (phase.value !== 'clarified') {
        ElMessage.error(resolveAiError(error, '生成失败'));
      }

      return;
    } finally {
      activity.value = 'idle';
      progressText.value = '';
    }

    // 跑完了但没过自检：能自动修的先自动修，别拿用户不认识的错误去烦他
    await autofixLoop();
  }

  /** 把后台进度写到界面上；每跑完一格重画一次画布，用户能看着表单一张张长出来 */
  let lastDoneStages = -1;

  function applyProgress(progress: AiStudioPipelineProgress | null) {
    pipelineProgress.value = progress;

    if (!progress) return;

    progressText.value = progress.message || STAGE_PROGRESS[progress.stage] || '正在生成';

    const doneStages = progress.stages.filter((s) => s.status === 'done').length;
    if (doneStages !== lastDoneStages) {
      lastDoneStages = doneStages;
      if (doneStages > 0) reloadAll().catch(() => {});
    }
  }

  /**
   * 跟着流水线的回合：状态行、阶段叙述、每张表单的 item_done、进度都从同一条事件流来。
   *
   * @returns false 表示服务端没开回合（老版本），调用方退回进度流 / 轮询
   */
  async function followPipelineTurn(current: AiStudioSession | null | undefined): Promise<boolean> {
    const running = current?.turn;
    if (!running || running.status !== 'running' || running.kind !== 'pipeline') return false;

    lastDoneStages = -1;
    const final = await turnState.follow(running);
    const failed = final?.status === 'failed' || (final === null && turn.status === 'failed');
    const reason = final?.message || turn.message || '生成失败';

    await reloadAll();
    turnState.reset(null);

    if (stopping.value) return true;
    if (failed) throw new Error(reason);

    return true;
  }

  /** @returns false 表示这条链路用不了，调用方该退回轮询 */
  async function streamPipeline(): Promise<boolean> {
    pipelineAbort = new AbortController();
    lastDoneStages = -1;

    try {
      const ok = await streamStudioPipeline(
        sessionId,
        {
          onProgress: ({ progress }) => applyProgress(progress),
          onDone: () => reloadAll(),
          onAborted: () => reloadAll(),
        },
        pipelineAbort.signal,
      );

      if (ok) await reloadAll();

      return ok;
    } catch (error) {
      // abort 是用户自己按的「停止」或离开页面，不是错误；后台不受影响
      if (stopping.value || pipelineAbort?.signal.aborted) return true;
      throw error;
    } finally {
      pipelineAbort = null;
    }
  }

  /**
   * 退回方案：每两秒看一次后台进度，直到它结束。
   *
   * 后台任务自己有半小时上限，这里只是等；真等不到就让用户刷新。
   */
  async function pollPipeline() {
    const deadline = Date.now() + 30 * 60 * 1000;
    lastDoneStages = -1;

    while (Date.now() < deadline) {
      if (stopping.value) return;

      // eslint-disable-next-line no-await-in-loop -- 就是在等后台
      await new Promise((resolve) => {
        setTimeout(resolve, 2000);
      });

      // eslint-disable-next-line no-await-in-loop
      const status = await fetchStudioPipelineStatus(sessionId);
      applyProgress(status.progress);

      if (status.progress?.status === 'failed') {
        // eslint-disable-next-line no-await-in-loop
        await reloadAll();
        throw new Error(status.progress.message || '生成失败');
      }

      if (status.done) {
        // eslint-disable-next-line no-await-in-loop
        await reloadAll();
        return;
      }
    }

    ElMessage.warning('等待生成超时，请刷新页面查看最新进度');
  }

  /**
   * 停止生成。后台这一段跑完就停，已经跑完的阶段留着，用户可以在版本历史里撤回。
   * 以前「断开连接 = 停止」的副作用没了，必须显式告诉服务端。
   */
  function stop() {
    if (activity.value !== 'running') return;

    stopping.value = true;
    stopStudioPipeline(sessionId)
      .then(() => reloadAll())
      .catch(() => {});
    pipelineAbort?.abort();
    turnState.abort();
    ElMessage.info('这一段跑完就会停下，随时可以让它接着生成');
  }

  /**
   * 自检没过就自动修一轮，修完接着往下跑。
   *
   * 上限两轮。第一轮多半能把「某张表单没生成出字段」这类偶发失败补上；两轮
   * 还在同一处失败，说明是需求本身有歧义，再重试只是重复烧 token，该让用户
   * 用一句话告诉它怎么改。
   *
   * 这里刻意不递归调 runPipeline —— 那会让 guard 的 busy 判断嵌套，也会让
   * 重试次数变成不可控的。
   */
  async function autofixLoop() {
    for (let round = 0; round < 2; round += 1) {
      if (stopping.value || phase.value !== 'needs_fix') return;

      // eslint-disable-next-line no-await-in-loop -- 一轮修完才知道要不要修下一轮
      const ok = await guard('running', '自动修复失败', async () => {
        progressText.value = '正在自动修复';
        await autofixStudioPipeline(sessionId);
        await reloadAll();
        return true;
      });

      if (!ok) return;

      // eslint-disable-next-line no-await-in-loop
      await guard('running', '生成失败', async () => {
        progressText.value = STAGE_PROGRESS[session.value?.stage ?? ''] ?? '正在生成';
        const started = await startStudioPipeline(sessionId);
        applyProgress(started.progress);
        if (started.done && started.progress?.status !== 'queued') {
          await reloadAll();
          return;
        }
        if (await followPipelineTurn(started.session)) return;
        if (await streamPipeline()) return;
        await pollPipeline();
      });
    }
  }

  /** 用户在「没生成好」卡片上手动点的那一轮修复 */
  async function autofix() {
    const ok = await guard('running', '自动修复失败', async () => {
      progressText.value = '正在自动修复';
      await autofixStudioPipeline(sessionId);
      await reloadAll();
      return true;
    });

    if (ok) await runPipeline();
  }

  /**
   * 让专家照行业蓝本补齐缺项。
   *
   * 后端一次只补一批，补完还剩就接着补，上限两轮 —— 和 autofixLoop 同一个
   * 道理：两轮还补不完，说明缺的那些东西客户本来就不需要，再补只是在生成
   * 没人会用的表单。
   */
  async function fillMissing() {
    for (let round = 0; round < 2; round += 1) {
      // eslint-disable-next-line no-await-in-loop -- 补完一批才知道还剩多少
      const result = await guard('filling', '补齐失败', async () => {
        progressText.value = '专家正在照蓝本补齐';
        const done = await fillStudioMissing(sessionId);
        await reloadAll();
        return done;
      });

      if (!result) return;

      if (!result.filled.length) {
        ElMessage.success('对照行业蓝本已经没有缺项了');
        return;
      }

      // eslint-disable-next-line no-await-in-loop -- 补出来的新表单要跑完字段才算数
      await runPipeline();

      if (result.remaining === 0) {
        ElMessage.success(`已补齐 ${result.filled.length} 项`);
        return;
      }
    }

    ElMessage.info('已补了两轮，剩下的可以直接告诉它该怎么改');
  }

  // ---------- 自然语言修改 ----------

  function setSelection(next: {
    kind: AiStudioSelection['kind'];
    formKey?: string;
    flowCode?: string;
    ids: string[];
  }) {
    // 选中整条数据流时是没有节点 id 的，这时靠 flowCode 定位，不能当成「什么都没选」
    const anchored = next.ids.length > 0 || (next.flowCode ?? '') !== '';
    selection.kind = anchored ? next.kind : null;
    selection.formKey = next.formKey ?? '';
    selection.flowCode = next.flowCode ?? '';
    selection.ids = [...next.ids];
  }

  function clearSelection() {
    selection.kind = null;
    selection.formKey = '';
    selection.flowCode = '';
    selection.ids = [];
  }

  function selectionPayload(): AiStudioSelection | undefined {
    return selection.kind
      ? {
          kind: selection.kind,
          formKey: selection.formKey || null,
          flowCode: selection.flowCode || null,
          ids: selection.ids,
        }
      : undefined;
  }

  /**
   * 对话框里说一句话。
   *
   * 由后端判断这句话是精确的小改动（直接改）、业务话（先出方案等他同意）、
   * 问题还是太含糊（反问）。桌上已经有方案时，说的话会被当作对方案的意见。
   */
  /** 聊天里说「生成演示数据」「清除演示数据」直接办，不劳模型判断 */
  const DEMO_SEED_WORDS = /^(请|帮我|给我)?(生成|填充|填点|造点|造些|加点|来点)(一些|一点|些|点)?演示数据(吧|呗)?[。！!]?$/u;
  const DEMO_CLEAR_WORDS = /^(请|帮我)?(清除|清空|删除|删掉|去掉|清掉)(所有|全部)?演示数据(吧|呗)?[。！!]?$/u;

  async function chat(text: string) {
    const trimmed = text.trim();

    if (DEMO_SEED_WORDS.test(trimmed)) {
      // 聊天里顺口一句不该直接追加第二批：已有的话提示去菜单里选「追加」或先清除
      if ((await seedDemoData()) === 'exists') {
        ElMessage.info(`这套系统里已经有 ${demoSummary.value?.live ?? '一些'} 条演示数据。要再加一批，请在右上角菜单里选「追加演示数据」，或先清除。`);
      }
      return;
    }

    if (DEMO_CLEAR_WORDS.test(trimmed)) {
      await clearDemoData();
      return;
    }

    const outcome = await guard('thinking', '处理失败', () =>
      settleChat(() => chatStudio(sessionId, { text: trimmed, selection: selectionPayload() })),
    );

    if (!outcome) return;

    await afterChat(outcome);
  }

  /**
   * 对话类接口统一这么收：工作台回 202 + 回合，就跟着回合跑到头，把 done 事件的
   * 载荷当结论；老服务端直接回结果就用结果。两条路最后都归一成 {@link AiStudioChatOutcome}。
   */
  async function settleChat(start: () => Promise<AiStudioChatStart>): Promise<AiStudioChatOutcome> {
    const accepted = await start();

    if (!isTurnStart(accepted)) {
      await reloadAll();
      return {
        kind: accepted.kind,
        needs_clarification: accepted.needs_clarification,
        resume_stage: accepted.resume_stage,
        blueprint_id: accepted.blueprint_id,
        version: accepted.version,
        rejected: (accepted.rejected ?? []).map((r) => r.message),
      };
    }

    // 用户那句话控制器已经落库了：先把它画出来，再慢慢看思考
    refreshMessages().catch(() => {});

    const { result } = await followTurn(accepted.turn);

    return {
      kind: (result?.kind as AiStudioChatOutcome['kind']) ?? '',
      needs_clarification: result?.needs_clarification === true,
      resume_stage: (result?.resume_stage as string | null) ?? null,
      blueprint_id: (result?.blueprint_id as number | null) ?? null,
      version: (result?.version as number | null) ?? null,
      rejected: Array.isArray(result?.rejected) ? result.rejected.map((r: unknown) => String(r)) : [],
    };
  }

  /**
   * 一句话改系统（不经过意图判断，直接当指令）。
   * 留着给需要「一定直接改」的调用方；对话框一律走 {@link chat}。
   */
  async function modify(instruction: string) {
    await chat(instruction);
  }

  /**
   * 对话返回之后的收尾：改了东西就把后续跑完。
   *
   * 改完可能要接着跑流水线：新增一张表单的话，字段、关联、审批流、自检都得
   * 重来一遍。后端用 resume_stage 告诉我们要不要接着跑。
   */
  async function afterChat(result: AiStudioChatOutcome) {
    if (result.kind === 'proposal') {
      // 方案卡 reloadAll 已经拉回来了；范围要留着：改进方案、同意执行都还在这个范围里
      return;
    }

    if (result.kind === 'accept_failed') {
      const reasons = result.rejected.slice(0, 3).join('；');
      ElMessage.warning(reasons ? `方案没能执行：${reasons}` : '方案没能执行');
      return;
    }

    if (result.kind !== 'edit' && result.kind !== 'accepted') return;

    clearSelection();

    if (result.needs_clarification) return;

    // 后台回合改完会自己把流水线拉起来（刷新页面也不会丢）；同步路径由这里推。
    // 两种情况 runPipeline 都是幂等的：后台在跑就只是订阅
    if (result.resume_stage || session.value?.turn?.kind === 'pipeline') {
      await runPipeline();
    }

    // 已发布的系统：改动要推到租户库才算数，否则用户在 CUBE 里看到的还是旧的
    if (published.value) {
      await sync();
    }
  }

  // ---------- 方案 ----------

  /** 点选了方案里的问题答案：AI 带着答案重出一版 */
  async function answerProposal(answers: Record<string, string>) {
    const current = proposal.value;
    if (!current) return;

    const result = await guard('thinking', '处理失败', () =>
      settleChat(() => answerStudioProposal(sessionId, current.id, answers)),
    );

    if (result) await afterChat(result);
  }

  /** 同意方案：真的改蓝图，之后同一句话直接改的后续 */
  async function acceptProposal() {
    const current = proposal.value;
    if (!current) return;

    const result = await guard('applying', '执行方案失败', () =>
      settleChat(() => acceptStudioProposal(sessionId, current.id)),
    );

    if (result) await afterChat(result);
  }

  async function rejectProposal() {
    const current = proposal.value;
    if (!current) return;

    await guard('thinking', '操作失败', async () => {
      await rejectStudioProposal(sessionId, current.id);
      await reloadAll();
      return true;
    });
  }

  // ---------- 撤回 ----------

  async function revert(blueprintId: number) {
    const ok = await guard('modifying', '撤回失败', async () => {
      await revertStudio(sessionId, blueprintId);
      await reloadAll();
      return true;
    });

    if (ok && published.value) {
      await sync();
    }
  }

  // ---------- 发布与同步 ----------

  /**
   * 等后台那趟落库跑完。
   *
   * 发布和同步都在网关的队列里跑，接口立刻回 202；这里每两秒看一次 run，
   * 直到它到终态。中途刷新页面也没关系：bootstrap 看到 run 还在跑会接着等。
   */
  async function waitForRun(
    runId: number,
    label: string,
    onTick?: (text: string, run: AiStudioSyncRun) => void,
  ): Promise<AiStudioSyncRun> {
    const deadline = Date.now() + 30 * 60 * 1000;
    let last: AiStudioSyncRun | null = null;

    while (Date.now() < deadline) {
      // eslint-disable-next-line no-await-in-loop -- 就是在等后台
      await new Promise((resolve) => {
        setTimeout(resolve, 2000);
      });

      // eslint-disable-next-line no-await-in-loop
      const status = await fetchStudioPublishStatus(sessionId);
      const run = status.run;

      if (!run || run.id !== runId) continue;

      last = run;
      progressText.value = run.total > 0
        ? `${label} ${run.done}/${run.total}${run.current_step ? `：${run.current_step}` : ''}`
        : label;
      onTick?.(progressText.value, run);

      if (run.finished) return run;
    }

    if (last) return last;
    throw new Error(`${label}超时，请刷新页面查看结果`);
  }

  /**
   * 等演示数据那一趟。
   *
   * 它是链在发布后面的另一条 run（kind=demo），发布刚结束时可能还没领到，
   * 所以先等它出现（最多等一分钟），再等它跑完。`afterRunId` 用来认出「这一次」
   * 而不是上一回留下的旧记录。
   */
  async function waitForDemoRun(
    afterRunId: number,
    onTick?: (text: string) => void,
  ): Promise<AiStudioSyncRun | null> {
    const appearBy = Date.now() + 60 * 1000;
    const deadline = Date.now() + 30 * 60 * 1000;
    let last: AiStudioSyncRun | null = null;

    progressText.value = '正在生成演示数据';

    while (Date.now() < deadline) {
      // eslint-disable-next-line no-await-in-loop -- 就是在等后台
      await new Promise((resolve) => {
        setTimeout(resolve, 2000);
      });

      // eslint-disable-next-line no-await-in-loop
      const status = await fetchStudioPublishStatus(sessionId, 'demo').catch(() => null);
      const run = status?.run ?? null;

      if (!run || run.id <= afterRunId) {
        if (Date.now() > appearBy) return last;
        continue;
      }

      last = run;
      progressText.value = run.total > 0
        ? `正在生成演示数据 ${Math.min(run.done, Math.max(run.total - 1, 0))}/${Math.max(run.total - 1, 0)} 张表单${run.current_step ? `：${run.current_step}` : ''}`
        : '正在生成演示数据';
      onTick?.(progressText.value);

      if (run.finished) return run;
    }

    return last;
  }

  function reportDemoRun(run: AiStudioSyncRun | null) {
    if (!run) {
      ElMessage.warning('演示数据任务没有按时开始，请稍后在菜单里再试一次');
      return;
    }

    const rows = Number(run.rows_written ?? 0);
    const stuck = Number(run.approvals_stuck ?? 0);
    const stuckNote = stuck > 0 ? `；有 ${stuck} 条流程单的审批没能自动走完，可能留在某位审批人的待办里` : '';

    if (run.status === 'succeeded') {
      ElMessage.success(`演示数据已就绪${rows ? `，共 ${rows} 条` : ''}，报表随后刷新`);
    } else if (run.status === 'partially_succeeded') {
      ElMessage.warning(`演示数据部分生成${rows ? `（${rows} 条）` : ''}，有几张表单没填上${stuckNote}，可以稍后再生成一次`);
    } else {
      ElMessage.error(run.errors?.[0]?.message ?? '演示数据没有生成成功');
    }

    announce();
    void refreshDemoSummary();
  }

  async function publish(options: { demoData?: boolean } = {}) {
    // 发布在网关队列里跑、不写事件流，用本地假回合把「正在建哪一步」用同一套样子摆出来
    const local = turnState.beginLocal('publish', '正在发布到系统');
    local.thinking(
      `用户已确认发布${options.demoData ? '并要求生成演示数据' : ''}，现在把表单、审批流、打印模板和报表建到系统里，建好的部分会立刻可用。`,
    );
    local.status('publish', '正在发布到系统');

    const result = await guard('publishing', '发布失败', async () => {
      const accepted = await publishStudio(sessionId, { demo_data: options.demoData === true });
      const run = accepted.run.finished
        ? (accepted.run as AiStudioSyncRun)
        : await waitForRun(accepted.run.id, '正在发布', (text) => local.status('publish', text));
      await reloadAll();

      local.status(
        'publish',
        run.status === 'succeeded' || run.status === 'partially_succeeded' ? '发布完成' : '发布遇到问题',
        'done',
      );

      // 发布成了才会链到演示数据；这一趟还在同一个「发布中」的忙碌态里等
      let demo: AiStudioSyncRun | null | undefined;

      if (options.demoData && (run.status === 'succeeded' || run.status === 'partially_succeeded')) {
        local.thinking('系统已经建好，接着往每张表单里写几条演示数据，报表和仪表盘马上就有东西看。');
        local.status('demo', '正在生成演示数据');
        demo = await waitForDemoRun(run.id, (text) => local.status('demo', text));
        local.status('demo', demo?.status === 'succeeded' ? '演示数据已就绪' : '演示数据部分生成', 'done');
      }

      return { run, demo };
    }).finally(() => {
      local.done();
      turnState.reset(null);
    });

    if (!result) return null;

    if (result.run.status === 'succeeded') {
      ElMessage.success('已发布，系统可以在 CUBE 里使用了');
      announce();

      if (result.demo !== undefined) reportDemoRun(result.demo);

      return result.run;
    }

    // 只差报表的那种「部分成功」不是失败：系统已经建好并标成已发布了，
    // 说清差多少、怎么补就行，别让他去点重试 —— 额度不够，重试也撞同一面墙
    if (publishGap.value) {
      ElMessage.warning({ message: publishGap.value.message, duration: 8000 });
      announce();

      return result.run;
    }

    ElMessage.warning('发布过程中有对象没建成，请查看失败清单后重试');

    return result.run;
  }

  /**
   * 告诉其它标签页这套系统变了。
   *
   * 用户常常一边在工作台里说话，一边在另一个标签页看着那套系统。不广播的话他
   * 看到的还是旧的栏目树，而他并不知道该按 F5。
   */
  function announce() {
    const appId = session.value?.target_system_app_id ?? 0;
    if (appId > 0) broadcastSystemAppChanged(appId);
  }

  /**
   * 演示数据账本统计（已有多少条）。菜单打开前 / 生成清除后刷新；
   * 拿不到（功能没开、还没发布）就当 0 条，不打扰用户。
   */
  const demoSummary = ref<AiStudioDemoSummary | null>(null);

  async function refreshDemoSummary() {
    if (!published.value) {
      demoSummary.value = null;
      return null;
    }

    demoSummary.value = await fetchStudioDemoSummary(sessionId).catch(() => null);
    return demoSummary.value;
  }

  /**
   * 已发布系统上主动生成演示数据。
   *
   * 账本里已经有演示数据时后端会拒绝（DEMO_EXISTS），避免手一抖灌两遍；这里把它
   * 变成一个明确的返回值 `'exists'`，由界面问用户「追加还是先清除」，而不是弹错。
   * 正在生成 / 清除（DEMO_BUSY）照常当错误提示。
   */
  async function seedDemoData(options: { append?: boolean } = {}): Promise<AiStudioSyncRun | 'exists' | null> {
    if (!published.value) {
      ElMessage.warning('先发布到系统，再生成演示数据');
      return null;
    }

    const before = (await fetchStudioPublishStatus(sessionId, 'demo').catch(() => null))?.run?.id ?? 0;
    let exists = false;

    const result = await guard('publishing', '生成演示数据失败', async () => {
      try {
        await seedStudioDemoData(sessionId, options);
      } catch (error) {
        if (aiErrorCode(error) === 'DEMO_EXISTS') {
          exists = true;
          return null;
        }
        throw error;
      }
      return { demo: await waitForDemoRun(before) };
    });

    if (exists) {
      await refreshDemoSummary();
      return 'exists';
    }
    if (!result) return null;

    reportDemoRun(result.demo);

    return result.demo;
  }

  /**
   * 一键清除演示数据。后端只按账本逐条核对后软删，真实数据碰不到；
   * 这里把明细说清楚：删了几条、几条本来就不在了、几条没删（核对不一致 / 上游报错）。
   */
  async function clearDemoData() {
    if (!published.value) {
      ElMessage.warning('这套系统还没有发布，没有演示数据可清');
      return null;
    }

    const result = await guard('publishing', '清除演示数据失败', async () => {
      progressText.value = '正在按账本逐条清除演示数据';
      return clearStudioDemoData(sessionId);
    });

    if (!result) return null;

    const parts: string[] = [];
    if (result.deleted > 0) parts.push(`已清除 ${result.deleted} 条`);
    if (result.gone > 0) parts.push(`${result.gone} 条此前已被删除`);
    if (result.mismatch > 0) parts.push(`${result.mismatch} 条核对不一致未删`);
    if (result.failed > 0) parts.push(`${result.failed} 条删除失败`);

    if (result.instances === 0 && result.remaining === 0) {
      ElMessage.info('账本里没有演示数据，什么都没动');
    } else if (result.remaining > 0) {
      ElMessage.warning(`${parts.join('，')}。没删掉的还留在账本里，可以稍后再清一次。`);
    } else {
      ElMessage.success(`${parts.join('，')}，真实数据未受影响，报表随后刷新`);
    }

    announce();
    void refreshDemoSummary();

    return result;
  }

  async function sync() {
    const local = turnState.beginLocal('sync', '正在同步改动');
    local.thinking('蓝图改好了，现在把这次的改动同步到已发布的系统里，CUBE 里看到的才是新的。');
    local.status('sync', '正在同步改动到系统');

    const result = await guard('syncing', '同步失败', async () => {
      const accepted = await syncStudio(sessionId);
      const run = accepted.run.finished
        ? accepted.run
        : await waitForRun(accepted.run.id, '正在同步', (text) => local.status('sync', text));
      await reloadAll();
      local.status('sync', (run.errors ?? []).length ? '同步完成，有几处没落地' : '同步完成', 'done');
      return { run };
    }).finally(() => {
      local.done();
      turnState.reset(null);
    });

    if (!result) return null;

    const changes = result.run.changes ?? [];
    const errors = (result.run.errors ?? []).map((e) => e.message);

    announce();

    // 出错才拦住人看。顺利的那些不该每改一句话就弹一次窗 ——「同步」是他
    // 说完那句话的必然后果，不是一件需要他确认的新事情
    if (errors.length) {
      lastSync.value = { changes, errors };
      ElMessage.warning('部分改动没能同步到系统，请查看变更清单');

      return result.run;
    }

    if (changes.length) {
      ElNotification({
        title: `已同步 ${changes.length} 处改动到系统`,
        message: changes.slice(0, 4).join('；') + (changes.length > 4 ? ' 等' : ''),
        type: 'success',
        duration: 4000,
        offset: 56,
      });
    }

    return result.run;
  }

  return {
    view,
    session,
    messages,
    activity,
    activityLabel,
    progressText,
    pipelineProgress,
    turn,
    lastItem,
    loadError,
    busy,
    stopping,
    lastSync,
    phase,
    published,
    hasUnpublishedChanges,
    publishGap,
    canModify,
    expert,
    canSwitchExpert,
    completeness,
    missingItems,
    selection,
    bootstrap,
    reloadAll,
    chooseExpert,
    runClarify,
    confirmClarify,
    adoptRecommended,
    askAgain,
    runOutline,
    confirmOutline,
    runPipeline,
    stop,
    autofix,
    fillMissing,
    setSelection,
    clearSelection,
    proposal,
    chat,
    modify,
    answerProposal,
    acceptProposal,
    rejectProposal,
    revert,
    publish,
    sync,
    demoSummary,
    refreshDemoSummary,
    seedDemoData,
    clearDemoData,
  };
}
