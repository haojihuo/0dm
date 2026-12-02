<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElIcon, ElSkeleton } from 'element-plus';
import { ArrowRight, Coin, Grid, User } from '@element-plus/icons-vue';
import type { PlanCenterOverview } from '@/service/api/plan-center';
import type { AiQuotaSummary } from '@/service/api/ai-quota';
import { formatPoints } from '@/service/api/ai-quota';

/**
 * 套餐与用量卡片：展示套餐状态、到期日、本月 AI 额度 / 成员席位 / CUBE 系统数值与简洁进度条。
 */
defineOptions({ name: 'HomePlanMini' });

const props = defineProps<{
  overview: PlanCenterOverview | null;
  quota: AiQuotaSummary | null;
  loading: boolean;
}>();

const router = useRouter();

const UNLIMITED_AT = 1_000_000_000;

const sub = computed(() => props.overview?.subscription ?? null);
const plan = computed(() => props.overview?.current_plan ?? null);
const isPlatform = computed(() => Boolean(props.overview?.is_platform));

const STATUS: Record<string, { label: string; tone: 'ok' | 'warn' | 'bad' }> = {
  active: { label: '服务中', tone: 'ok' },
  grace: { label: '宽限期', tone: 'warn' },
  expired: { label: '已到期', tone: 'bad' },
  frozen: { label: '已冻结', tone: 'bad' },
};

const status = computed(() => STATUS[sub.value?.status ?? ''] ?? { label: '服务中', tone: 'ok' as const });

function fmtDate(v: string | null | undefined) {
  if (!v) return '长期';
  return v.match(/^(\d{4}-\d{2}-\d{2})/)?.[1] ?? v;
}

function limitText(key: 'max_employees' | 'max_cube_systems') {
  const limit = plan.value?.quotas[key] ?? 0;
  return limit >= UNLIMITED_AT ? '不限' : String(limit);
}

function usedText(key: 'max_employees' | 'max_cube_systems') {
  const used = props.overview?.usage[key];
  return used === null || used === undefined ? '—' : String(used);
}

interface Row {
  key: string;
  label: string;
  used: string;
  limit: string;
  percent: number;
  visualWidth: number;
  icon: typeof Coin;
}

function buildAiRow(q: AiQuotaSummary): Row {
  const limitUnlimited = q.unlimited || !q.enforced;
  const visual = limitUnlimited
    ? Math.min(65, Math.max(12, Math.round(Math.log10((q.used || 1) + 1) * 28)))
    : Math.max(4, q.percent);
  return {
    key: 'ai',
    label: '本月 AI 额度',
    used: `${formatPoints(q.used)} 点`,
    limit: limitUnlimited ? '不限' : `${formatPoints(q.limit)} 点`,
    percent: limitUnlimited ? 0 : q.percent,
    visualWidth: visual,
    icon: Coin,
  };
}

function buildPlanRow(key: 'max_employees' | 'max_cube_systems'): Row {
  const limit = plan.value?.quotas[key] ?? 0;
  const used = props.overview?.usage[key] ?? null;
  const unlimited = limit >= UNLIMITED_AT;
  const percent = used !== null && !unlimited && limit > 0 ? Math.min(100, Math.round((used / limit) * 100)) : 0;
  const visual = unlimited
    ? Math.min(55, Math.max(10, 12 + Number(used ?? 0) * 2))
    : Math.max(percent, used ? 6 : 0);
  return {
    key,
    label: key === 'max_employees' ? '成员席位' : 'CUBE 系统',
    used: usedText(key),
    limit: limitText(key),
    percent,
    visualWidth: visual,
    icon: key === 'max_employees' ? User : Grid,
  };
}

const rows = computed<Row[]>(() => {
  const out: Row[] = [];
  if (props.quota) out.push(buildAiRow(props.quota));
  if (plan.value) {
    out.push(buildPlanRow('max_employees'), buildPlanRow('max_cube_systems'));
  }
  return out;
});

function tone(p: number) {
  if (p >= 100) return 'is-bad';
  if (p >= 80) return 'is-warn';
  return '';
}

function go() {
  router.push({ name: 'plan-center' as never });
}
</script>

<template>
  <section class="pm">
    <header class="pm__head">
      <h2 class="pm__title">套餐与用量</h2>
      <button type="button" class="pm__more" @click="go">
        <span>套餐中心</span>
        <ElIcon :size="13"><ArrowRight /></ElIcon>
      </button>
    </header>

    <ElSkeleton v-if="loading && !overview" :rows="3" animated />

    <template v-else>
      <div class="pm__plan">
        <strong>{{ isPlatform ? '平台企业' : sub?.plan_name || '未订阅' }}</strong>
        <span v-if="!isPlatform" class="pm__status" :class="`is-${status.tone}`">{{ status.label }}</span>
        <small v-if="!isPlatform">到期 {{ fmtDate(sub?.expires_at) }}</small>
      </div>

      <div v-if="isPlatform" class="pm__platform">平台企业不受套餐额度限制。</div>

      <ul v-else class="pm__rows">
        <li v-for="r in rows" :key="r.key" class="pm__row">
          <div class="pm__row-top">
            <span class="pm__row-label">
              <ElIcon class="pm__row-icon" :size="15">
                <component :is="r.icon" />
              </ElIcon>
              <span>{{ r.label }}</span>
            </span>
            <b class="pm__row-val">
              {{ r.used }} <i>/ {{ r.limit }}</i>
            </b>
          </div>
          <div class="pm__bar" :class="tone(r.percent)">
            <i :style="{ width: `${r.visualWidth}%` }" />
          </div>
        </li>
      </ul>
    </template>
  </section>
</template>

<style scoped lang="scss">
.pm {
  display: flex;
  flex-direction: column;
  padding: 22px 24px;
  border-radius: 12px;
  border: 1px solid #e6ebf5;
  background: #ffffff;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.03);

  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 14px;
  }

  &__title {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
    color: #1e293b;
  }

  &__more {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    padding: 0;
    border: 0;
    background: transparent;
    font-size: 13px;
    font-weight: 500;
    color: #4f46e5;
    cursor: pointer;

    &:hover {
      color: #4338ca;
    }
  }

  &__plan {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 16px;

    strong {
      font-size: 17px;
      font-weight: 700;
      color: #1e293b;
    }

    small {
      font-size: 12px;
      color: #64748b;
    }
  }

  &__status {
    padding: 2px 8px;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 600;

    &.is-ok {
      color: #059669;
      background: #ecfdf5;
    }

    &.is-warn {
      color: #b45309;
      background: #fffbeb;
    }

    &.is-bad {
      color: #dc2626;
      background: #fef2f2;
    }
  }

  &__platform {
    padding: 14px;
    border-radius: 10px;
    background: #f8fafc;
    font-size: 13px;
    color: #64748b;
  }

  &__rows {
    display: flex;
    flex-direction: column;
    gap: 14px;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__row-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 7px;
    font-size: 13px;
  }

  &__row-label {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    color: #475569;
  }

  &__row-icon {
    color: #64748b;
  }

  &__row-val {
    font-weight: 700;
    color: #1e293b;
    font-variant-numeric: tabular-nums;

    i {
      font-style: normal;
      font-weight: 400;
      color: #94a3b8;
    }
  }

  &__bar {
    height: 6px;
    overflow: hidden;
    border-radius: 999px;
    background: #eef2f8;

    i {
      display: block;
      height: 100%;
      border-radius: 999px;
      background: linear-gradient(90deg, #4f46e5, #6366f1);
      transition: width 0.25s ease;
    }

    &.is-warn i {
      background: #f59e0b;
    }

    &.is-bad i {
      background: #ef4444;
    }
  }
}
</style>
