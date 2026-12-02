<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElButton, ElIcon, ElInput, ElOption, ElSelect, ElTag } from 'element-plus';
import { Close, MagicStick, Promotion } from '@element-plus/icons-vue';
import type {
  AiStudioMessage,
  AiStudioPipelineProgress,
  AiStudioSession,
  AiStudioStatusLine,
} from '@/service/api/ai-studio';
import type { AiTool } from '@/service/api/ai-tools';
import { describeOps } from '../composables/describe-ops';
import { type AiToolSuggestion, type ToolPickChip, composeBindInstruction } from '../composables/use-ai-tool-picker';
import type { SwarmProgress } from '../composables/use-swarm';
import type { TurnState } from '../composables/use-turn';
import GenerationProgress from './generation-progress.vue';
import StatusLine from './status-line.vue';
import StreamJsonPanel from './stream-json-panel.vue';
import ThinkingBlock from './thinking-block.vue';

defineOptions({ name: 'AiStudioChatPanel' });

const props = defineProps<{
  session: AiStudioSession;
  messages: AiStudioMessage[];
  /** 正在直播的回合；idle 时不画 */
  turn?: TurnState;
  /** 流水线进度（回合是 pipeline 时在直播区画进度条） */
  pipelineProgress?: AiStudioPipelineProgress | null;
  /**
   * 右边蜂群看板画到哪了（看板没开时是 null）。有它的时候进度条跟着看板走，
   * 不跟着后端走；后端全做完、看板还在补画的那一段，进度条也留着。
   */
  swarmProgress?: SwarmProgress | null;
  busy: boolean;
  activityLabel: string;
  progressText: string;
  canModify: boolean;
  /** 当前选区的人话描述，空串表示没选中任何东西 */
  selectionLabel: string;
  /** 栏目 key → 栏目名，用来把改动清单里的 key 说成人名 */
  formNames: Record<string, string>;
  /** 正在跑流水线，可以按停 */
  stoppable: boolean;
  /** 桌上有一份待确认的方案：这时说的话是对方案的意见 */
  hasProposal?: boolean;
  /** 企业已发布的 AI 小工具：输入框敲 / 可选，选中后这句话就是「把工具挂到表单上」 */
  aiTools?: AiTool[];
  /** 可挂的表单（key / name），选了工具但没有选区时让用户指定 */
  forms?: Array<{ key: string; name: string }>;
  /** 主动建议：某张表单有图片字段却没挂工具 */
  toolSuggestions?: AiToolSuggestion[];
  /** 当前选区所在表单 key（选中字段 / 表单时有） */
  selectionFormKey?: string;
}>();

const emit = defineEmits<{
  (e: 'send', text: string): void;
  (e: 'unselect'): void;
  (e: 'revert', blueprintId: number): void;
  (e: 'stop'): void;
  (e: 'need-tools'): void;
  (e: 'dismiss-suggestion', id: string): void;
}>();

const draft = ref('');
const scroller = ref<HTMLElement>();

// ---------- / 选 AI 小工具 ----------

/** 选中的工具芯片；发送时把它和这句话拼成挂载指令 */
const toolChip = ref<ToolPickChip | null>(null);
const pickerIndex = ref(0);

/** 光标前最后一个 token 以 / 开头（行首或空白后）→ 弹工具列表 */
const slashQuery = computed<string | null>(() => {
  const text = draft.value;
  const m = /(?:^|\s)\/([^\s/]*)$/.exec(text);
  return m ? m[1] : null;
});

const pickerOpen = computed(() => slashQuery.value !== null && props.canModify);

const pickerItems = computed<AiTool[]>(() => {
  if (slashQuery.value === null) return [];
  const q = slashQuery.value.toLowerCase();
  const list = props.aiTools ?? [];
  if (!q) return list.slice(0, 8);
  return list.filter((t) => t.name.toLowerCase().includes(q) || (t.description ?? '').toLowerCase().includes(q)).slice(0, 8);
});

watch(pickerOpen, (open) => {
  if (open) {
    pickerIndex.value = 0;
    emit('need-tools');
  }
});

watch(pickerItems, () => {
  if (pickerIndex.value >= pickerItems.value.length) pickerIndex.value = 0;
});

function pickTool(tool: AiTool) {
  // 把 /xxx 那段从输入里抹掉，其余保留
  draft.value = draft.value.replace(/(^|\s)\/[^\s/]*$/, '$1').trimEnd();
  toolChip.value = { tool, formKey: props.selectionFormKey || toolChip.value?.formKey || '' };
}

function clearTool() {
  toolChip.value = null;
}

function onKeydown(evt: Event | KeyboardEvent) {
  if (!(evt instanceof KeyboardEvent)) return;
  const e = evt;
  if (!pickerOpen.value || !pickerItems.value.length) {
    if (e.key === 'Enter' && e.ctrlKey) send();
    return;
  }
  if (e.key === 'ArrowDown') {
    e.preventDefault();
    pickerIndex.value = (pickerIndex.value + 1) % pickerItems.value.length;
  } else if (e.key === 'ArrowUp') {
    e.preventDefault();
    pickerIndex.value = (pickerIndex.value - 1 + pickerItems.value.length) % pickerItems.value.length;
  } else if (e.key === 'Enter' || e.key === 'Tab') {
    e.preventDefault();
    const tool = pickerItems.value[pickerIndex.value];
    if (tool) pickTool(tool);
  } else if (e.key === 'Escape') {
    e.preventDefault();
    draft.value = draft.value.replace(/(^|\s)\/[^\s/]*$/, '$1');
  }
}

/** 选区切到某张表单时，芯片跟着指向它 */
watch(
  () => props.selectionFormKey,
  (key) => {
    if (toolChip.value && key) toolChip.value = { ...toolChip.value, formKey: key };
  },
);

function applySuggestion(s: AiToolSuggestion) {
  toolChip.value = { tool: s.tool, formKey: s.formKey };
  emit('dismiss-suggestion', s.id);
}

const chipFormName = computed(() => props.forms?.find((f) => f.key === toolChip.value?.formKey)?.name ?? '');

interface Bubble {
  id: number;
  /** user = 我说的，assistant = AI 说的 */
  side: 'user' | 'assistant';
  /** say = 一句话气泡；thinking = 深度思考；status = 状态行 */
  kind: 'say' | 'thinking' | 'status';
  lines: AiStudioStatusLine[];
  scopes: Array<{ scope: string; label: string; text: string }>;
  text: string;
  time: string;
  /** 这条消息产出了一版蓝图，可以撤回到它之前 */
  blueprintId: number | null;
  selection: string;
  /** 这一轮改了什么，人话版 */
  changes: string[];
  /** 还没落到服务端的那条，界面上要弱化显示 */
  pending: boolean;
  /** 这条是方案的分析文字，卡片本身在下面 */
  proposal: boolean;
}

const SELECTION_NOUNS: Record<string, string> = {
  field: '字段',
  flow_node: '审批节点',
  flow_branch: '审批分支',
  column: '栏目',
  print: '打印模板',
  data_flow: '报表',
};

/**
 * 我按下发送、服务端还没回执的那句话。
 *
 * 一次修改要跑一趟模型，几秒到几十秒。这几十秒里如果对话区不显示他刚说的话，
 * 人的第一反应是「没发出去」，于是再按一次发送。
 */
const pending = ref<string[]>([]);

/** 服务端回来了就把乐观气泡撤掉：这时候真正的那条已经在 messages 里了 */
watch(
  () => props.busy,
  (now, before) => {
    if (before && !now) pending.value = [];
  },
);

function describeSelection(message: AiStudioMessage): string {
  const selection = message.selection;
  if (!selection) return '';

  const noun = SELECTION_NOUNS[selection.kind] ?? '';
  const count = selection.ids?.length ?? 0;

  // 整条数据流没有节点 id，说「报表 × 0」比不说更糟
  return count > 0 ? `${noun} × ${count}` : noun;
}

/**
 * 只渲染人看得懂的消息。
 *
 * 后端已经按 is_conversation 过滤过一轮（模型每一步返回的整份 JSON 蓝图和上千字
 * 的阶段提示词都不在里面），这里只负责分清谁说的：role=user 是我，其余是 AI。
 */
const bubbles = computed<Bubble[]>(() => {
  const list: Bubble[] = props.messages
    .filter((message) => {
      const kind = message.kind ?? 'say';
      if (kind === 'status') return (message.payload?.lines?.length ?? 0) > 0;
      if (kind === 'thinking') {
        return (message.payload?.scopes ?? []).some((s) => s.text.trim() !== '');
      }
      return message.content.trim().length > 0;
    })
    .map((message) => ({
      id: message.id,
      side: message.role === 'user' ? 'user' : 'assistant',
      kind: message.kind ?? 'say',
      lines: message.payload?.lines ?? [],
      scopes: (message.payload?.scopes ?? []).map((s) => ({
        scope: s.scope ?? '',
        label: s.label ?? '',
        text: s.text,
      })),
      text: message.content,
      time: (message.created_at ?? '').slice(11, 16),
      blueprintId: message.blueprint_id,
      selection: describeSelection(message),
      changes: describeOps(message.ops, props.formNames),
      pending: false,
      proposal: !!message.proposal_id,
    }));

  pending.value.forEach((text, index) => {
    list.push({
      id: -1 - index,
      side: 'user',
      kind: 'say',
      lines: [],
      scopes: [],
      text,
      time: '',
      blueprintId: null,
      selection: '',
      changes: [],
      pending: true,
      proposal: false,
    });
  });

  return list;
});

/** 直播中的回合有没有东西可画 */
const turnLive = computed(() => !!props.turn && props.turn.status !== 'idle');

/** 流水线的回合正在直播：进度条画在直播区里 */
const pipelineLive = computed(
  () => turnLive.value && props.turn?.kind === 'pipeline' && Boolean(props.pipelineProgress),
);

/**
 * 后端的回合已经结束（或这一趟没有回合），右边的看板还在把欠的画完：
 * 进度条单独留在对话最下面，画完才撤。
 */
const swarmTail = computed(() => Boolean(props.swarmProgress) && !pipelineLive.value);

/** 直播区的内容体量：变了就跟着滚到底 */
const turnBulk = computed(() => {
  const t = props.turn;
  if (!t) return 0;
  return (
    t.statusLines.length * 1000 +
    t.thinking.reduce((n, s) => n + s.text.length, 0) +
    t.json.reduce((n, s) => n + s.text.length, 0)
  );
});

/**
 * 用户往上翻看旧消息时别把他拽回底部。
 * 离底部 80px 以内算「正在看最新的」，只有这时才自动跟随。
 */
function nearBottom() {
  const el = scroller.value;
  if (!el) return true;
  return el.scrollHeight - el.scrollTop - el.clientHeight < 80;
}

watch(
  () => [props.messages.length, pending.value.length, props.busy, turnLive.value, swarmTail.value] as const,
  async () => {
    await nextTick();
    if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight;
  },
);

watch(turnBulk, async () => {
  if (!nearBottom()) return;
  await nextTick();
  if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight;
});

/**
 * 进度条多出「刚做好」那一行、输入框上面多出几条建议，都会把最下面的东西挤出视野
 * （进度条正好在最下面）。原本在看最新的就跟下去。
 */
watch(
  () => [Boolean(props.swarmProgress?.recent), props.toolSuggestions?.length ?? 0] as const,
  async () => {
    if (!nearBottom()) return;
    await nextTick();
    if (scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight;
  },
);

const placeholder = computed(() => {
  if (!props.canModify) return '生成中，稍等一下再说';
  if (toolChip.value) return '可以补一句，比如「只填设备名称和型号」「上传后自动识别」；直接发送就按默认挂';
  if (props.hasProposal) return '对方案有什么意见直接说，比如「不用单独建表，放到工单里就行」';
  if (props.selectionLabel) return `说说${props.selectionLabel}要怎么改，或者描述一下这块的业务`;
  const slash = props.aiTools?.length ? '；输入 / 可选 AI 小工具挂到表单上' : '';
  return `可以说具体改动，也可以直接说业务，比如「我们企业还会有过程控制人」${slash}`;
});

function send() {
  const raw = draft.value.trim();
  if (!props.canModify) return;
  if (!raw && !toolChip.value) return;

  const text = toolChip.value ? composeBindInstruction(toolChip.value, chipFormName.value, raw) : raw;

  pending.value = [...pending.value, text];
  emit('send', text);
  draft.value = '';
  toolChip.value = null;
}
</script>

<template>
  <div class="ai-chat flex flex-col overflow-hidden">
    <div ref="scroller" class="ai-chat__scroller min-h-0 flex-1 overflow-y-auto px-3 py-3.5">
      <div class="ai-chat__intent rd-10px px-3 py-2.5 text-13px leading-relaxed">
        <div class="mb-1 text-12px text-[var(--el-text-color-secondary)] font-600">你最初说的</div>
        {{ session.intent_text }}
      </div>

      <template v-for="bubble in bubbles" :key="bubble.id">
        <!-- 状态行 / 深度思考不是「说话」，不装气泡，顺着 AI 那一侧贴着放 -->
        <div v-if="bubble.kind === 'status'" class="ai-chat__aside mt-3">
          <StatusLine :lines="bubble.lines" />
        </div>

        <div v-else-if="bubble.kind === 'thinking'" class="ai-chat__aside mt-3">
          <ThinkingBlock :scopes="bubble.scopes" :default-expanded="false" />
        </div>

        <div
          v-else
          class="ai-chat__row mt-3.5 flex items-start gap-2"
          :class="`ai-chat__row--${bubble.side}`"
        >
          <span class="ai-chat__avatar shrink-0" :class="`ai-chat__avatar--${bubble.side}`">
            <ElIcon v-if="bubble.side === 'assistant'" :size="14"><MagicStick /></ElIcon>
            <template v-else>我</template>
          </span>

          <div
            class="ai-chat__bubble min-w-0"
            :class="[`ai-chat__bubble--${bubble.side}`, { 'is-pending': bubble.pending }]"
          >
            <div
              v-if="bubble.selection || bubble.time"
              class="mb-1 flex items-center gap-1.5 text-11px"
            >
              <ElTag v-if="bubble.selection" size="small" effect="dark" class="ai-chat__chip">
                {{ bubble.selection }}
              </ElTag>
              <ElTag v-if="bubble.proposal" size="small" effect="dark" class="ai-chat__chip">
                方案
              </ElTag>
              <span class="ai-chat__time">{{ bubble.pending ? '发送中' : bubble.time }}</span>
            </div>

            <div class="whitespace-pre-wrap break-words text-13px leading-relaxed">
              {{ bubble.text }}
            </div>

            <!-- 改了什么：让用户不用去画布上逐个找差别 -->
            <ul v-if="bubble.changes.length" class="ai-chat__ops m-0 mt-2 rd-6px py-1.5 pl-5 pr-2">
              <li v-for="(change, index) in bubble.changes" :key="index" class="text-12px leading-6">
                {{ change }}
              </li>
            </ul>

            <ElButton
              v-if="bubble.blueprintId"
              class="ai-chat__revert mt-1"
              size="small"
              text
              type="primary"
              :disabled="busy"
              @click="emit('revert', bubble.blueprintId)"
            >
              撤回这次改动
            </ElButton>
          </div>
        </div>
      </template>

      <!--
        正在进行的回合：状态行一条条亮起来，深度思考逐字流出来，目录 JSON 在小面板里打字。
        回合结束后这些会以消息的形式落下来，直播区同一帧退场。
      -->
      <div v-if="turnLive && turn" class="ai-chat__aside ai-chat__live mt-3 flex flex-col gap-2">
        <StatusLine :lines="turn.statusLines" />
        <ThinkingBlock
          v-if="turn.thinking.length"
          :scopes="turn.thinking"
          :streaming="turn.status === 'running'"
        />
        <StreamJsonPanel v-if="turn.json.length" :streams="turn.json" />
        <GenerationProgress
          v-if="pipelineLive"
          :progress="pipelineProgress ?? null"
          :shown="swarmProgress"
          :stoppable="stoppable"
          @stop="emit('stop')"
        />
        <div v-if="turn.status === 'failed' && turn.message" class="text-12px text-[var(--el-color-danger)]">
          {{ turn.message }}
        </div>
      </div>

      <!-- 后端做完了，右边的看板还在画：进度条留着，数字是画到第几件 -->
      <div v-if="swarmTail" class="ai-chat__aside mt-3">
        <GenerationProgress
          :progress="pipelineProgress ?? null"
          :shown="swarmProgress"
          :stoppable="stoppable"
          @stop="emit('stop')"
        />
      </div>

      <!-- 需求确认卡、目录确认卡由外面塞进来：它们的数据和动作都属于整页 -->
      <div class="ai-chat__cards mt-3.5 flex flex-col gap-2.5">
        <slot name="cards" />
      </div>

      <div v-if="busy && !turnLive" class="ai-chat__running mt-3.5 rd-10px px-3 py-2.5 text-13px">
        <div class="flex items-center gap-2">
          <span class="ai-chat__dots shrink-0">
            <i />
            <i />
            <i />
          </span>
          <span class="font-600">{{ activityLabel }}</span>
          <ElButton v-if="stoppable" class="ml-auto" size="small" text @click="emit('stop')">
            停止
          </ElButton>
        </div>
        <div v-if="progressText" class="mt-1 text-12px text-[var(--el-text-color-secondary)]">
          {{ progressText }}
        </div>
      </div>
    </div>

    <div class="ai-chat__composer shrink-0 p-2.5">
      <!-- 主动建议：有图片字段没挂工具的表单 -->
      <div v-if="canModify && !toolChip && toolSuggestions?.length" class="ai-chat__suggest mb-1.5 flex flex-col gap-1">
        <div v-for="s in toolSuggestions" :key="s.id" class="ai-chat__suggest-row flex items-center gap-1.5 rd-6px px-2 py-1 text-12px">
          <ElIcon :size="12" class="shrink-0"><MagicStick /></ElIcon>
          <span class="min-w-0 flex-1 truncate">{{ s.text }}</span>
          <ElButton size="small" text type="primary" class="ai-chat__suggest-btn" @click="applySuggestion(s)">挂上</ElButton>
          <ElButton size="small" text class="ai-chat__suggest-btn" @click="emit('dismiss-suggestion', s.id)">
            <ElIcon :size="12"><Close /></ElIcon>
          </ElButton>
        </div>
      </div>

      <div v-if="selectionLabel || toolChip" class="mb-1.5 flex flex-wrap items-center gap-1.5">
        <ElTag v-if="selectionLabel" size="small" closable type="primary" effect="light" @close="emit('unselect')">
          已选中 {{ selectionLabel }}
        </ElTag>
        <template v-if="toolChip">
          <ElTag size="small" closable effect="dark" class="ai-chat__tool-chip" @close="clearTool">
            <ElIcon :size="11" class="mr-0.5"><MagicStick /></ElIcon>
            挂 AI 小工具「{{ toolChip.tool.name }}」
          </ElTag>
          <template v-if="!selectionFormKey">
            <span class="text-12px text-[var(--el-text-color-secondary)]">到</span>
            <ElSelect v-model="toolChip.formKey" size="small" placeholder="让 AI 定位 / 选一张表单" clearable class="ai-chat__form-pick">
              <ElOption v-for="f in forms ?? []" :key="f.key" :label="f.name" :value="f.key" />
            </ElSelect>
          </template>
        </template>
      </div>

      <div class="ai-chat__box relative rd-10px">
        <!-- / 工具列表：贴在输入框上方 -->
        <div v-if="pickerOpen" class="ai-chat__picker rd-8px">
          <div class="ai-chat__picker-head px-2.5 py-1.5 text-11px">选一个 AI 小工具挂到表单上（↑↓ 选择，Enter 确定）</div>
          <div v-if="!pickerItems.length" class="px-2.5 py-2 text-12px text-[var(--el-text-color-secondary)]">
            {{ aiTools?.length ? '没有匹配的工具' : '企业还没有已发布的 AI 小工具，先到左侧「AI 小工具」里创建并发布' }}
          </div>
          <button
            v-for="(t, i) in pickerItems"
            :key="t.id"
            type="button"
            class="ai-chat__picker-item w-full flex items-center gap-2 px-2.5 py-1.5 text-left"
            :class="{ 'is-active': i === pickerIndex }"
            @mousedown.prevent="pickTool(t)"
            @mouseenter="pickerIndex = i"
          >
            <span class="ai-chat__picker-name shrink-0 text-13px font-600">{{ t.name }}</span>
            <span class="min-w-0 flex-1 truncate text-12px text-[var(--el-text-color-secondary)]">{{ t.description }}</span>
            <ElTag size="small" effect="plain" class="shrink-0">v{{ t.version }}</ElTag>
          </button>
        </div>

        <ElInput
          v-model="draft"
          type="textarea"
          :rows="3"
          resize="none"
          maxlength="2000"
          :disabled="!canModify"
          :placeholder="placeholder"
          @keydown="onKeydown"
        />

        <div class="flex items-center justify-between px-2 pb-2">
          <span class="text-11px text-[var(--el-text-color-placeholder)]">Ctrl + Enter 发送{{ aiTools?.length ? ' · / 选小工具' : '' }}</span>
          <ElButton
            size="small"
            type="primary"
            round
            :disabled="!canModify || (!draft.trim() && !toolChip)"
            @click="send"
          >
            <ElIcon class="mr-1"><Promotion /></ElIcon>
            发送
          </ElButton>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-chat {
  background: var(--ai-chat-bg);
}

.ai-chat__scroller {
  scrollbar-gutter: stable;
}

.ai-chat__intent {
  border: 1px solid var(--ai-line);
  background: var(--el-bg-color);
  color: var(--el-text-color-regular);
}

/* 我说的话靠右、AI 说的话靠左：不看颜色也能一眼分清谁在说 */
.ai-chat__row--user {
  flex-direction: row-reverse;
}

.ai-chat__avatar {
  display: flex;
  width: 24px;
  height: 24px;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  font-size: 11px;
  font-weight: 600;
  line-height: 1;
}

.ai-chat__avatar--assistant {
  background: var(--ai-accent-soft);
  color: var(--el-color-primary);
}

.ai-chat__avatar--user {
  background: var(--el-fill-color);
  color: var(--el-text-color-regular);
}

.ai-chat__bubble {
  max-width: calc(100% - 34px);
  padding: 8px 10px;
  border-radius: 10px;
  animation: ai-chat-in 0.18s ease-out;

  &.is-pending {
    opacity: 0.65;
  }
}

.ai-chat__bubble--assistant {
  border: 1px solid var(--ai-line);
  background: var(--el-bg-color);
  color: var(--el-text-color-primary);
  border-top-left-radius: 3px;
}

.ai-chat__bubble--user {
  background: var(--el-color-primary);
  color: #fff;
  border-top-right-radius: 3px;

  .ai-chat__time {
    color: rgb(255 255 255 / 70%);
  }
}

.ai-chat__bubble--assistant .ai-chat__time {
  color: var(--el-text-color-placeholder);
}

.ai-chat__chip {
  --el-tag-bg-color: rgb(255 255 255 / 22%);
  --el-tag-border-color: transparent;
  --el-tag-text-color: currentcolor;

  height: 16px;
  padding: 0 5px;
}

.ai-chat__bubble--assistant .ai-chat__chip {
  --el-tag-bg-color: var(--ai-accent-soft);
  --el-tag-text-color: var(--el-color-primary);
}

.ai-chat__ops {
  background: var(--ai-accent-soft);
  color: var(--el-text-color-regular);
  list-style: disc;
}

.ai-chat__revert {
  height: 22px;
  padding: 0;
}

.ai-chat__running {
  border: 1px solid var(--ai-line);
  background: var(--el-bg-color);
}

/* 和 AI 气泡左对齐：头像 24px + 间距 8px */
.ai-chat__aside {
  padding-left: 32px;
}

.ai-chat__live {
  animation: ai-chat-in 0.18s ease-out;
}

/* 三点呼吸灯：比进度条更像「它在想」，也不会假装自己知道进度 */
.ai-chat__dots {
  display: inline-flex;
  gap: 3px;

  i {
    width: 5px;
    height: 5px;
    border-radius: 50%;
    background: var(--el-color-primary);
    animation: ai-chat-dot 1.1s ease-in-out infinite;
  }

  i:nth-child(2) {
    animation-delay: 0.18s;
  }

  i:nth-child(3) {
    animation-delay: 0.36s;
  }
}

.ai-chat__composer {
  border-top: 1px solid var(--ai-line);
  background: var(--el-bg-color);
}

.ai-chat__suggest-row {
  background: var(--ai-accent-soft);
  color: var(--el-text-color-regular);

  .el-icon {
    color: var(--el-color-primary);
  }
}

.ai-chat__suggest-btn {
  height: 20px;
  padding: 0 4px;
}

.ai-chat__tool-chip {
  --el-tag-bg-color: #5b4bd6;
  --el-tag-border-color: #5b4bd6;
}

.ai-chat__form-pick {
  width: 180px;
}

.ai-chat__picker {
  position: absolute;
  right: 0;
  bottom: calc(100% + 6px);
  left: 0;
  z-index: 20;
  max-height: 260px;
  overflow-y: auto;
  background: var(--el-bg-color);
  border: 1px solid var(--ai-line);
  box-shadow: 0 6px 20px rgb(0 0 0 / 10%);
}

.ai-chat__picker-head {
  color: var(--el-text-color-placeholder);
  border-bottom: 1px solid var(--ai-line);
}

.ai-chat__picker-item {
  cursor: pointer;
  background: transparent;
  border: none;

  &.is-active {
    background: var(--ai-accent-soft);
  }
}

.ai-chat__picker-name {
  color: var(--el-text-color-primary);
}

.ai-chat__box {
  border: 1px solid var(--ai-line);
  background: var(--el-bg-color);
  transition: border-color 0.15s;

  &:focus-within {
    border-color: var(--el-color-primary);
  }

  :deep(.el-textarea__inner) {
    padding: 8px 10px;
    border: none;
    background: transparent;
    box-shadow: none;
  }
}

@keyframes ai-chat-in {
  from {
    opacity: 0;
    transform: translateY(4px);
  }
}

@keyframes ai-chat-dot {
  0%,
  100% {
    opacity: 0.25;
    transform: translateY(0);
  }

  50% {
    opacity: 1;
    transform: translateY(-2px);
  }
}
</style>
