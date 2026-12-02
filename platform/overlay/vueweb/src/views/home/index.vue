<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  fetchMyApprovalTasks,
  fetchMyCcTasks,
  fetchMyInitiatedInstances,
} from '@/service/api/approval-runtime';
import { fetchStudioSessions } from '@/service/api/ai-studio';
import { fetchInsightSystems } from '@/service/api/ai-insight';
import { fetchAiQuota } from '@/service/api/ai-quota';
import { fetchPlanCenterOverview } from '@/service/api/plan-center';
import type { AiStudioSessionSummary } from '@/service/api/ai-studio';
import type { AiInsightSystem } from '@/service/api/ai-insight';
import type { AiQuotaSummary } from '@/service/api/ai-quota';
import type { PlanCenterOverview } from '@/service/api/plan-center';
import { useSystemConfigListStore } from '@/store/modules/system-config-list';
import ApprovalApps from './modules/approval-apps.vue';
import type { ApprovalCounts } from './modules/approval-apps.vue';
import HeroLaunch from './modules/hero-launch.vue';
import MySystems from './modules/my-systems.vue';
import InsightEntry from './modules/insight-entry.vue';
import PlanMini from './modules/plan-mini.vue';
import Announcements from './modules/announcements.vue';
import { fetchHomeTodoCount } from './modules/todo-count';

/**
 * 首页 = 工作台（jdy2 overlay 覆盖上游 home/index.vue）。
 *
 * 布局：
 * 1. 顶部浅蓝紫渐变 AI 横幅（HeroLaunch）
 * 2. 四张横向紧凑审批卡片（ApprovalApps：我的待办 / 我发起的 / 我的已办 / 抄送我的）
 * 3. 中部左右分栏：左「我的系统」、右「套餐与用量」
 * 4. 底部左右分栏：左「AI 问数」、右「公告与更新」
 */
defineOptions({ name: 'HomeWorkbench' });

const systemListStore = useSystemConfigListStore();

const approvalCounts = reactive<ApprovalCounts>({
  todo: null,
  initiated: null,
  done: null,
  cc: null,
});

const generating = ref<AiStudioSessionSummary[] | null>(null);
const insightSystems = ref<AiInsightSystem[] | null>(null);
const quota = ref<AiQuotaSummary | null>(null);
const overview = ref<PlanCenterOverview | null>(null);
const systemsLoading = ref(true);
const insightLoading = ref(true);
const planLoading = ref(true);

const heroRef = ref<InstanceType<typeof HeroLaunch> | null>(null);

const systems = computed(() => systemListStore.accessibleItems);
const systemCount = computed(() => (systemsLoading.value && !systems.value.length ? null : systems.value.length));
const generatingCount = computed(() => (generating.value === null ? null : generating.value.length));

/** 还在工作台里、没发布也没归档的会话 */
const GENERATING_PHASES = new Set(['drafting', 'clarified', 'outlined', 'generating', 'needs_fix', 'ready']);

async function loadApprovalCounts() {
  fetchHomeTodoCount().then((n) => {
    approvalCounts.todo = n;
  });
  fetchMyInitiatedInstances()
    .then((list) => {
      approvalCounts.initiated = list.length;
    })
    .catch(() => {
      approvalCounts.initiated = 0;
    });
  fetchMyApprovalTasks({ status: 'done', taskType: 'approve' })
    .then((list) => {
      approvalCounts.done = list.length;
    })
    .catch(() => {
      approvalCounts.done = 0;
    });
  fetchMyCcTasks()
    .then((list) => {
      approvalCounts.cc = list.length;
    })
    .catch(() => {
      approvalCounts.cc = 0;
    });
}

async function loadSystems() {
  systemsLoading.value = true;
  try {
    if (!systemListStore.accessibleItems.length) await systemListStore.fetchAccessibleList();
  } catch {
    // 侧栏菜单同源，这里失败不单独提示
  }
  try {
    const all = await fetchStudioSessions();
    generating.value = all.filter((s) => GENERATING_PHASES.has(s.phase) && !s.target_system_app_id);
  } catch {
    generating.value = [];
  } finally {
    systemsLoading.value = false;
  }
}

async function loadInsight() {
  insightLoading.value = true;
  try {
    insightSystems.value = await fetchInsightSystems();
  } catch {
    insightSystems.value = [];
  } finally {
    insightLoading.value = false;
  }
}

async function loadPlan() {
  planLoading.value = true;
  const [q, o] = await Promise.allSettled([fetchAiQuota(), fetchPlanCenterOverview()]);
  quota.value = q.status === 'fulfilled' ? q.value : null;
  overview.value = o.status === 'fulfilled' ? o.value : null;
  planLoading.value = false;
}

onMounted(() => {
  loadApprovalCounts();
  loadSystems();
  loadInsight();
  loadPlan();
});
</script>

<template>
  <div class="home">
    <HeroLaunch
      ref="heroRef"
      :system-count="systemCount"
      :todo-count="approvalCounts.todo"
      :generating-count="generatingCount"
    />

    <ApprovalApps :todo-count="approvalCounts.todo" :counts="approvalCounts" />

    <div class="home__split">
      <MySystems
        class="home__left"
        :systems="systems"
        :generating="generating"
        :loading="systemsLoading"
        @launch="heroRef?.focus()"
      />
      <PlanMini
        class="home__right"
        :overview="overview"
        :quota="quota"
        :loading="planLoading"
      />
    </div>

    <div class="home__split">
      <InsightEntry
        class="home__left"
        :systems="insightSystems"
        :loading="insightLoading"
      />
      <Announcements class="home__right" />
    </div>
  </div>
</template>

<style scoped lang="scss">
.home {
  display: flex;
  flex-direction: column;
  gap: 20px;
  padding-bottom: 20px;

  &__split {
    display: grid;
    grid-template-columns: minmax(0, 7fr) minmax(0, 5fr);
    gap: 20px;
    align-items: stretch;

    @media (max-width: 1100px) {
      grid-template-columns: 1fr;
    }
  }

  &__left,
  &__right {
    min-width: 0;
    height: 100%;
  }
}
</style>
