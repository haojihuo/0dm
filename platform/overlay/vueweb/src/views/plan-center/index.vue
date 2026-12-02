<script setup lang="ts">
import { type Component, computed, onMounted, ref } from 'vue';
import { ElButton, ElIcon, ElMessageBox, ElSkeleton } from 'element-plus';
import {
  Avatar,
  Bell,
  Box,
  Calendar,
  Clock,
  Connection,
  Cpu,
  DataLine,
  Document,
  EditPen,
  FolderOpened,
  Grid,
  Headset,
  Link,
  List,
  Lock,
  MagicStick,
  Medal,
  Postcard,
  Promotion,
  Refresh,
  Select,
  Service,
  Shop,
  StarFilled,
  User,
  UserFilled,
  WarningFilled,
} from '@element-plus/icons-vue';
import {
  PLAN_FEATURE_KEYS,
  PLAN_QUOTA_KEYS,
  type PlanCenterOverview,
  type PlanCenterPlan,
  type PlanFeatureKey,
  type PlanQuotaKey,
  fetchPlanCenterOverview,
} from '@/service/api/plan-center';

defineOptions({ name: 'PlanCenter' });

interface QuotaMeta {
  label: string;
  unit: string;
  icon: Component;
  /** 图标底色 */
  color: string;
  /** cap：单项上限，没有「已用量」的概念 */
  kind?: 'cap';
}

const QUOTA_META: Record<PlanQuotaKey, QuotaMeta> = {
  max_super_admins: { label: '超级管理员', unit: '人', icon: Avatar, color: '#7c5cff' },
  max_admins: { label: '管理员', unit: '人', icon: UserFilled, color: '#4d6bfe' },
  max_employees: { label: '成员', unit: '人', icon: User, color: '#12b3a6' },
  max_cube_systems: { label: 'CUBE 系统', unit: '个', icon: Grid, color: '#ff7a45' },
  max_records: { label: '数据条数', unit: '条', icon: DataLine, color: '#13a8c2' },
  attachment_storage_mb: { label: '附件存储', unit: 'MB', icon: FolderOpened, color: '#f5a623' },
  single_file_mb: { label: '单文件大小', unit: 'MB', icon: Document, color: '#5b8def', kind: 'cap' },
  data_factory_cards: { label: '数据工厂卡片', unit: '张', icon: Cpu, color: '#eb4d9a' },
  max_install_products: { label: '可安装产品', unit: '个', icon: Box, color: '#52c41a' },
  ai_traffic_quota: { label: 'AI 额度', unit: '点 / 月', icon: MagicStick, color: '#9254de' },
};

/** 用量分组 */
const QUOTA_GROUPS: { title: string; desc: string; keys: PlanQuotaKey[] }[] = [
  { title: '人员席位', desc: '按权限级别统计当前企业的在职账号', keys: ['max_super_admins', 'max_admins', 'max_employees'] },
  {
    title: '搭建与数据',
    desc: '可搭建的系统、可安装的产品与数据规模',
    keys: ['max_cube_systems', 'max_install_products', 'max_records', 'data_factory_cards'],
  },
  {
    title: '存储与 AI',
    desc: '附件空间、单文件限制与每月 AI 额度（1 点 ≈ 1,000 token，覆盖 AI 生成 / 问数 / 报告，每月 1 日重置）',
    keys: ['attachment_storage_mb', 'single_file_mb', 'ai_traffic_quota'],
  },
];

const FEATURE_META: Record<PlanFeatureKey, { label: string; desc: string; icon: Component; color: string }> = {
  permissionConfig: { label: '权限配置', desc: '角色、部门与数据权限', icon: Lock, color: '#4d6bfe' },
  formDesigner: { label: '表单设计', desc: '拖拽搭建表单与字段', icon: EditPen, color: '#7c5cff' },
  formPublish: { label: '表单发布', desc: '对外发布与分享填写', icon: Promotion, color: '#12b3a6' },
  approvalFlow: { label: '审批流', desc: '多级审批与流程节点', icon: Connection, color: '#ff7a45' },
  messagePush: { label: '消息推送', desc: '站内信与提醒通知', icon: Bell, color: '#f5a623' },
  qrSettings: { label: '二维码', desc: '扫码填报与查看', icon: Postcard, color: '#13a8c2' },
  productCenterAccess: { label: '产品中心', desc: '安装平台提供的产品', icon: Shop, color: '#52c41a' },
  operationLog: { label: '操作日志', desc: '操作记录与审计留痕', icon: List, color: '#5b8def' },
  apiAccess: { label: 'API 接口', desc: '系统集成与接口访问', icon: Link, color: '#eb4d9a' },
  dedicatedSupport: { label: '专属支持', desc: '专属客户经理服务', icon: Headset, color: '#9254de' },
};

const STATUS_META: Record<string, { label: string; tone: 'ok' | 'warn' | 'bad' }> = {
  active: { label: '服务中', tone: 'ok' },
  grace: { label: '宽限期', tone: 'warn' },
  expired: { label: '已到期', tone: 'bad' },
  frozen: { label: '已冻结', tone: 'bad' },
};

/** 普惠智巡套餐快照的状态（契约 v1.2 §4.5） */
const BRIDGE_STATUS_META: Record<string, { label: string; tone: 'ok' | 'warn' | 'bad' }> = {
  ACTIVE: { label: '服务中', tone: 'ok' },
  EXPIRED: { label: '已到期', tone: 'bad' },
  NONE: { label: '未购买', tone: 'bad' },
};

/** 平台「无限套餐」把额度存成 2000000000 这类哨兵值，超过这个数按「不限」展示 */
const UNLIMITED_AT = 1_000_000_000;

/** 套餐卡里展示的额度项 */
const SUMMARY_QUOTAS: PlanQuotaKey[] = ['max_employees', 'max_admins', 'max_cube_systems', 'max_records', 'attachment_storage_mb', 'data_factory_cards'];

const loading = ref(false);
const errorMessage = ref('');
const data = ref<PlanCenterOverview | null>(null);

const sub = computed(() => data.value?.subscription ?? null);
const current = computed(() => data.value?.current_plan ?? null);
/** 已绑定普惠智巡：套餐由对方统一售卖，这里只展示、不售卖 */
const bridge = computed(() => data.value?.bridge ?? null);
const managed = computed(() => !!bridge.value?.bound);
const bridgePlan = computed(() => bridge.value?.plan ?? null);
const managedBy = computed(() => bridge.value?.managed_by || '普惠智巡');

const statusMeta = computed(() => {
  if (managed.value) {
    if (bridge.value?.locked && !bridgePlan.value?.lowcode_enabled) return { label: '未开通', tone: 'bad' as const };
    if (!bridgePlan.value) return { label: '待同步', tone: 'warn' as const };
    return BRIDGE_STATUS_META[bridgePlan.value.status] ?? { label: bridgePlan.value.status, tone: 'warn' as const };
  }
  return STATUS_META[sub.value?.status ?? ''] ?? { label: '未知', tone: 'warn' as const };
});
const heroName = computed(() => {
  if (managed.value) return bridgePlan.value?.plan_name?.trim() || (bridgePlan.value ? '暂无套餐' : '套餐同步中');
  return sub.value?.plan_name?.trim() || current.value?.name || '暂无套餐';
});
const otherPlans = computed(() => (managed.value ? [] : (data.value?.catalog ?? []).filter((p) => !p.is_current)));

/** 普惠智巡席位：已用 = 三类账号之和（任一项未统计则不显示已用） */
const seatUsage = computed(() => {
  const seats = bridgePlan.value?.seats ?? null;
  if (seats === null) return null;
  const u = data.value?.usage ?? {};
  const parts = [u.max_super_admins, u.max_admins, u.max_employees];
  const used = parts.every((v) => typeof v === 'number') ? (parts as number[]).reduce((a, b) => a + b, 0) : null;
  return { seats, used, percent: used === null ? 0 : seats <= 0 ? 100 : Math.min(100, Math.round((used / seats) * 100)) };
});
/** 推荐：收费套餐取中间档（3 档推第 2 档），只有一两档就推第一档；没有收费套餐不推荐 */
const recommendedId = computed(() => {
  const paid = otherPlans.value.filter((p) => !isFree(p));
  if (!paid.length) return null;
  return paid[Math.floor((paid.length - 1) / 2)]?.id ?? null;
});

const remainingDays = computed(() => {
  if (managed.value) {
    const end = bridgePlan.value?.end_at;
    if (!bridgePlan.value || !end) return null;
    const ts = Date.parse(end.replace(' ', 'T'));
    return Number.isFinite(ts) ? Math.max(0, Math.ceil((ts - Date.now()) / 86_400_000)) : null;
  }
  const d = sub.value?.remaining_days;
  return typeof d === 'number' && Number.isFinite(d) ? Math.max(0, d) : null;
});
/** 超过 10 年当作长期有效；普惠智巡 endAt 为空 = 永不过期 */
const longTerm = computed(() =>
  managed.value
    ? !!bridgePlan.value && bridgePlan.value.status === 'ACTIVE' && !bridgePlan.value.end_at
    : remainingDays.value !== null && remainingDays.value > 3650,
);
const expiresAt = computed(() => (managed.value ? bridgePlan.value?.end_at ?? null : sub.value?.expires_at ?? null));

const notice = computed(() => {
  const s = sub.value;
  if (!s || data.value?.is_platform) return null;
  if (managed.value) {
    if (bridge.value?.locked) {
      return { tone: 'bad', text: `${bridge.value.lock_message || '机构套餐当前不可用'}。系统已切换为只读模式。` };
    }
    if (!bridgePlan.value) return { tone: 'warn', text: `本企业已绑定${managedBy.value}机构，正在等待对方同步套餐信息。` };
    if (remainingDays.value !== null && remainingDays.value <= 15) {
      return { tone: 'warn', text: `${managedBy.value}套餐将在 ${remainingDays.value} 天后到期，请在${managedBy.value}续费。` };
    }
    return null;
  }
  if (s.status === 'frozen') return { tone: 'bad', text: '企业套餐已冻结，数据只读。请联系平台恢复。' };
  if (s.status === 'expired') return { tone: 'bad', text: '套餐已到期，数据只读、无法新增与修改。请尽快续费或升级。' };
  if (s.status === 'grace') {
    return { tone: 'warn', text: `套餐已过期，正处于宽限期（截止 ${formatDate(s.grace_ends_at)}），宽限期结束后数据将变为只读。` };
  }
  if (remainingDays.value !== null && remainingDays.value <= 15) {
    return { tone: 'warn', text: `套餐将在 ${remainingDays.value} 天后到期，请提前续费。` };
  }
  return null;
});

interface QuotaRow {
  key: PlanQuotaKey;
  meta: QuotaMeta;
  limit: number;
  used: number | null;
  unlimited: boolean;
  percent: number;
  full: boolean;
}

function quotaRow(key: PlanQuotaKey): QuotaRow {
  const meta = QUOTA_META[key];
  const limit = current.value?.quotas[key] ?? 0;
  const used = meta.kind === 'cap' ? null : (data.value?.usage[key] ?? null);
  const unlimited = limit >= UNLIMITED_AT;
  const percent =
    used === null || unlimited ? 0 : limit <= 0 ? (used > 0 ? 100 : 0) : Math.min(100, Math.round((used / limit) * 100));
  return { key, meta, limit, used, unlimited, percent, full: used !== null && !unlimited && used >= limit };
}

const quotaGroups = computed(() =>
  current.value ? QUOTA_GROUPS.map((g) => ({ ...g, rows: g.keys.map(quotaRow) })) : [],
);

const enabledFeatureCount = computed(() =>
  current.value ? PLAN_FEATURE_KEYS.filter((k) => current.value?.features[k]).length : 0,
);

function formatDate(value: string | null | undefined): string {
  const text = value?.trim() ?? '';
  if (!text) return '—';
  return text.match(/^(\d{4}-\d{2}-\d{2})/)?.[1] ?? text;
}

function formatDateTime(value: string | null | undefined): string {
  const text = value?.trim() ?? '';
  if (!text) return '—';
  return text.match(/^(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2})/)?.[1]?.replace('T', ' ') ?? text;
}

function tierText(level: number): string {
  return level > 0 ? `L${level}` : '—';
}

/** 数字部分与单位分开，方便大小字排版 */
function splitAmount(key: PlanQuotaKey, value: number): { num: string; unit: string } {
  const { unit } = QUOTA_META[key];
  if (value >= UNLIMITED_AT) return { num: '∞', unit: '不限' };
  if (unit === 'MB' && value >= 1024) {
    const gb = value / 1024;
    return { num: Number.isInteger(gb) ? String(gb) : gb.toFixed(1), unit: 'GB' };
  }
  return { num: value.toLocaleString(), unit };
}

function formatAmount(key: PlanQuotaKey, value: number): string {
  const { num, unit } = splitAmount(key, value);
  if (num === '∞') return '不限';
  return unit ? `${num} ${unit}` : num;
}

function fullHint(row: QuotaRow): string {
  if (row.key === 'ai_traffic_quota') {
    return row.limit === 0 ? '当前套餐不含 AI 能力，升级后可用' : '本月 AI 额度已用完，下月 1 日重置；升级套餐可立即恢复';
  }
  return row.limit === 0 ? '当前套餐不含此项' : '已用满，无法继续新增';
}

function barTone(row: QuotaRow): string {
  if (row.percent >= 100) return 'bad';
  if (row.percent >= 80) return 'warn';
  return 'ok';
}

function isFree(plan: PlanCenterPlan): boolean {
  return plan.charge_mode === 'free' || (plan.price <= 0 && plan.discount_price <= 0);
}

function priceText(plan: PlanCenterPlan): { now: string; origin: string | null; free: boolean } {
  if (isFree(plan)) return { now: '免费', origin: null, free: true };
  const hasDiscount = plan.discount_price > 0 && plan.discount_price < plan.price;
  return {
    now: (hasDiscount ? plan.discount_price : plan.price).toLocaleString(),
    origin: hasDiscount ? `¥${plan.price.toLocaleString()}` : null,
    free: false,
  };
}

function cycleText(plan: PlanCenterPlan): string {
  if (plan.billing_cycle?.trim()) return `/ ${plan.billing_cycle.trim()}`;
  if (plan.default_days > 0) return `/ ${plan.default_days} 天`;
  return '';
}

function isUp(plan: PlanCenterPlan, key: PlanQuotaKey): boolean {
  return !!current.value && plan.quotas[key] > current.value.quotas[key];
}

function contactUpgrade(plan?: PlanCenterPlan) {
  const target = plan ? `「${plan.name}」` : '续费';
  const contact = data.value?.contact?.trim() || '请联系平台客服或您的客户经理办理。';
  ElMessageBox.alert(contact, plan ? `升级到${target}` : '续费当前套餐', {
    confirmButtonText: '知道了',
  });
}

async function load() {
  loading.value = true;
  errorMessage.value = '';
  try {
    data.value = await fetchPlanCenterOverview();
  } catch (e: unknown) {
    const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
    errorMessage.value = msg || '套餐信息加载失败，请稍后重试';
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div class="plan-center">
    <header class="pc-head">
      <div class="pc-head__title">
        <span class="pc-head__icon"><ElIcon><Medal /></ElIcon></span>
        <div>
          <h1>套餐中心</h1>
          <p>查看本企业的套餐、权益用量，以及可升级的套餐</p>
        </div>
      </div>
      <ElButton round :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
    </header>

    <div v-if="loading && !data" class="pc-card pc-loading">
      <ElSkeleton :rows="8" animated />
    </div>

    <div v-else-if="errorMessage && !data" class="pc-card pc-error">
      <span class="pc-error__icon"><ElIcon><WarningFilled /></ElIcon></span>
      <h2>{{ errorMessage }}</h2>
      <ElButton type="primary" round @click="load">重试</ElButton>
    </div>

    <template v-else-if="data">
      <section v-if="data.is_platform" class="pc-hero pc-hero--platform">
        <div class="pc-hero__glow pc-hero__glow--a" />
        <div class="pc-hero__glow pc-hero__glow--b" />
        <div class="pc-hero__main">
          <div class="pc-hero__eyebrow">平台企业</div>
          <h2 class="pc-hero__name">无需套餐</h2>
          <p class="pc-hero__desc">平台企业不受套餐额度限制。套餐的创建与上下架请到「平台管理 → 套餐配置」。</p>
        </div>
      </section>

      <template v-else>
        <div v-if="notice" class="pc-notice" :class="`is-${notice.tone}`">
          <ElIcon><WarningFilled /></ElIcon>
          <span>{{ notice.text }}</span>
          <ElButton v-if="!managed" size="small" round :type="notice.tone === 'bad' ? 'danger' : 'warning'" @click="contactUpgrade()">
            续费 / 升级
          </ElButton>
          <span v-else class="pc-notice__tag">请在{{ managedBy }}办理</span>
        </div>

        <!-- 当前套餐 -->
        <section class="pc-hero" :class="`is-${statusMeta.tone}`">
          <div class="pc-hero__glow pc-hero__glow--a" />
          <div class="pc-hero__glow pc-hero__glow--b" />
          <ElIcon class="pc-hero__watermark"><Medal /></ElIcon>

          <div class="pc-hero__main">
            <div class="pc-hero__eyebrow">
              <ElIcon><StarFilled /></ElIcon>
              当前套餐
              <template v-if="managed">
                <i class="pc-hero__dot" />
                <ElIcon><Connection /></ElIcon>
                由{{ managedBy }}统一管理
              </template>
            </div>
            <h2 class="pc-hero__name">
              {{ heroName }}
              <span class="pc-hero__status">
                <i />
                {{ statusMeta.label }}
              </span>
            </h2>
            <p v-if="managed" class="pc-hero__desc">
              本企业已与{{ managedBy }}机构<template v-if="bridge?.partner_name">「{{ bridge?.partner_name }}」</template>绑定，
              套餐的购买、续费与成员席位由{{ managedBy }}统一管理，生效后自动同步到这里。
            </p>
            <p v-else-if="current?.description" class="pc-hero__desc">{{ current.description }}</p>
            <div v-if="!managed" class="pc-hero__actions">
              <ElButton class="pc-hero__btn" round @click="contactUpgrade()">续费</ElButton>
              <ElButton v-if="otherPlans.length" class="pc-hero__btn pc-hero__btn--ghost" round @click="contactUpgrade(otherPlans[0])">
                升级套餐
              </ElButton>
            </div>
          </div>

          <dl class="pc-hero__facts">
            <div class="pc-fact">
              <dt><ElIcon><Clock /></ElIcon>剩余天数</dt>
              <dd>
                <template v-if="longTerm"><strong>长期</strong></template>
                <template v-else-if="remainingDays !== null"><strong>{{ remainingDays }}</strong><small>天</small></template>
                <template v-else><strong>—</strong></template>
              </dd>
            </div>
            <div class="pc-fact">
              <dt><ElIcon><Calendar /></ElIcon>到期日期</dt>
              <dd><strong class="is-text">{{ longTerm ? '长期有效' : formatDate(expiresAt) }}</strong></dd>
            </div>
            <div v-if="!managed && sub?.grace_ends_at && !longTerm" class="pc-fact">
              <dt><ElIcon><Clock /></ElIcon>宽限期截止</dt>
              <dd><strong class="is-text">{{ formatDate(sub.grace_ends_at) }}</strong></dd>
            </div>
            <div v-if="managed && seatUsage" class="pc-fact">
              <dt><ElIcon><User /></ElIcon>成员席位</dt>
              <dd>
                <template v-if="seatUsage.used !== null"><strong>{{ seatUsage.used }}</strong><small>/ {{ seatUsage.seats }} 人</small></template>
                <template v-else><strong>{{ seatUsage.seats }}</strong><small>人</small></template>
              </dd>
            </div>
            <div v-else-if="managed && bridgePlan" class="pc-fact">
              <dt><ElIcon><Medal /></ElIcon>套餐档位</dt>
              <dd><strong class="is-text">{{ tierText(bridgePlan.tier_level) }}</strong></dd>
            </div>
            <div class="pc-fact">
              <dt><ElIcon><Select /></ElIcon>已开通功能</dt>
              <dd><strong>{{ enabledFeatureCount }}</strong><small>/ {{ PLAN_FEATURE_KEYS.length }}</small></dd>
            </div>
          </dl>
        </section>

        <!-- 权益用量 -->
        <section v-if="current" class="pc-section">
          <div class="pc-section__head">
            <h2>权益用量</h2>
            <p v-if="managed">额度按津点云当前套餐档统计；成员席位上限以{{ managedBy }}推送的为准</p>
            <p v-else>已用 / 额度；未统计的项目只显示额度</p>
          </div>
          <div class="pc-groups">
            <div v-for="group in quotaGroups" :key="group.title" class="pc-card pc-group">
              <div class="pc-group__head">
                <h3>{{ group.title }}</h3>
                <p>{{ group.desc }}</p>
              </div>
              <div class="pc-group__rows">
                <div v-for="row in group.rows" :key="row.key" class="pc-quota" :class="{ 'is-full': row.full }">
                  <span class="pc-quota__icon" :style="{ '--c': row.meta.color }">
                    <ElIcon><component :is="row.meta.icon" /></ElIcon>
                  </span>
                  <div class="pc-quota__body">
                    <div class="pc-quota__top">
                      <span class="pc-quota__label">{{ row.meta.label }}</span>
                      <span class="pc-quota__value">
                        <template v-if="row.meta.kind === 'cap'">
                          <strong :class="{ 'is-inf': row.unlimited }">{{ splitAmount(row.key, row.limit).num }}</strong>
                          <small>{{ row.unlimited ? '不限' : `${splitAmount(row.key, row.limit).unit} 上限` }}</small>
                        </template>
                        <template v-else-if="row.used !== null">
                          <strong>{{ row.used.toLocaleString() }}</strong>
                          <small>/ {{ formatAmount(row.key, row.limit) }}</small>
                        </template>
                        <template v-else>
                          <strong :class="{ 'is-inf': row.unlimited }">{{ splitAmount(row.key, row.limit).num }}</strong>
                          <small>{{ row.unlimited ? '不限' : `${splitAmount(row.key, row.limit).unit} 额度` }}</small>
                        </template>
                      </span>
                    </div>
                    <div class="pc-bar" :class="[`is-${barTone(row)}`, { 'is-inf': row.unlimited || row.used === null }]">
                      <i :style="{ width: `${row.unlimited || row.used === null ? 100 : Math.max(row.percent, row.used ? 3 : 0)}%` }" />
                    </div>
                    <div v-if="row.full" class="pc-quota__hint">{{ fullHint(row) }}</div>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </section>

        <!-- 功能权益 -->
        <section v-if="current" class="pc-section">
          <div class="pc-section__head">
            <h2>功能权益</h2>
            <p>已开通 {{ enabledFeatureCount }} 项，共 {{ PLAN_FEATURE_KEYS.length }} 项</p>
          </div>
          <div class="pc-features">
            <div
              v-for="key in PLAN_FEATURE_KEYS"
              :key="key"
              class="pc-card pc-feature"
              :class="{ 'is-off': !current.features[key] }"
              :style="{ '--c': FEATURE_META[key].color }"
            >
              <span class="pc-feature__icon"><ElIcon><component :is="FEATURE_META[key].icon" /></ElIcon></span>
              <div class="pc-feature__text">
                <div class="pc-feature__label">{{ FEATURE_META[key].label }}</div>
                <div class="pc-feature__desc">{{ FEATURE_META[key].desc }}</div>
              </div>
              <span class="pc-feature__state">
                <ElIcon><Select v-if="current.features[key]" /><Lock v-else /></ElIcon>
                {{ current.features[key] ? '已开通' : '未开通' }}
              </span>
            </div>
          </div>
        </section>

        <!-- 已绑定普惠智巡：套餐由对方统一管理，不出售卖入口（契约 v1.2 §4.5） -->
        <section v-if="managed" class="pc-section">
          <div class="pc-section__head">
            <h2>套餐管理</h2>
            <p>套餐由{{ managedBy }}统一管理</p>
          </div>
          <div class="pc-card pc-managed" :class="{ 'is-locked': bridge?.locked }">
            <span class="pc-managed__icon"><ElIcon><Connection /></ElIcon></span>
            <div class="pc-managed__text">
              <h3>套餐由{{ managedBy }}统一管理</h3>
              <p>
                本企业已与{{ managedBy }}机构<template v-if="bridge?.partner_name">「{{ bridge?.partner_name }}」</template>绑定。
                套餐购买、续费、升级以及成员席位调整，请在{{ managedBy }}机构控台「套餐与账单」里办理；办理完成后会自动同步到津点云，无需在这里操作。
              </p>
              <p v-if="bridge?.locked" class="pc-managed__lock">
                <ElIcon><Lock /></ElIcon>
                {{ bridge?.lock_message || '机构套餐当前不可用' }}，系统为只读模式。
              </p>
            </div>
            <dl v-if="bridgePlan" class="pc-managed__meta">
              <div><dt>套餐</dt><dd>{{ bridgePlan.plan_name || '—' }}<small v-if="bridgePlan.plan_code">{{ bridgePlan.plan_code }}</small></dd></div>
              <div><dt>档位</dt><dd>{{ tierText(bridgePlan.tier_level) }}</dd></div>
              <div><dt>成员席位</dt><dd>{{ bridgePlan.seats === null ? '按津点云套餐档' : `${bridgePlan.seats} 人` }}</dd></div>
              <div><dt>有效期</dt><dd>{{ formatDate(bridgePlan.start_at) }} ~ {{ bridgePlan.end_at ? formatDate(bridgePlan.end_at) : '长期' }}</dd></div>
              <div><dt>AI 业务系统搭建</dt><dd :class="bridgePlan.lowcode_enabled ? 'is-on' : 'is-off'">{{ bridgePlan.lowcode_enabled ? '已开通' : '未开通' }}</dd></div>
              <div><dt>同步时间</dt><dd>{{ formatDateTime(bridgePlan.snapshot_at) }}</dd></div>
            </dl>
            <dl v-else class="pc-managed__meta">
              <div><dt>套餐</dt><dd>等待{{ managedBy }}同步</dd></div>
            </dl>
          </div>
        </section>

        <!-- 可选套餐 -->
        <section v-else class="pc-section">
          <div class="pc-section__head">
            <h2>可选套餐</h2>
            <p>平台当前对外提供的套餐，升级由客户经理为您办理</p>
          </div>

          <div v-if="!otherPlans.length" class="pc-card pc-empty">
            <span class="pc-empty__icon"><ElIcon><Service /></ElIcon></span>
            <div class="pc-empty__text">
              <h3>更多套餐即将开放</h3>
              <p>平台暂未开放其它可选套餐。如需扩充人数、系统或存储额度，可直接联系客服定制。</p>
            </div>
            <ElButton type="primary" round @click="contactUpgrade()">联系客服</ElButton>
          </div>

          <div v-else class="pc-plans">
            <article
              v-for="plan in otherPlans"
              :key="plan.id"
              class="pc-card pc-plan"
              :class="{ 'is-recommended': plan.id === recommendedId }"
            >
              <span v-if="plan.id === recommendedId" class="pc-plan__ribbon">推荐</span>
              <header class="pc-plan__head">
                <h3>{{ plan.name }}</h3>
                <p v-if="plan.description">{{ plan.description }}</p>
              </header>
              <div class="pc-plan__price">
                <template v-if="priceText(plan).free">
                  <strong class="is-free">免费</strong>
                </template>
                <template v-else>
                  <em>¥</em>
                  <strong>{{ priceText(plan).now }}</strong>
                  <small>{{ cycleText(plan) }}</small>
                  <s v-if="priceText(plan).origin">{{ priceText(plan).origin }}</s>
                </template>
              </div>
              <ElButton type="primary" round class="pc-plan__action" @click="contactUpgrade(plan)">联系升级</ElButton>
              <ul class="pc-plan__quotas">
                <li v-for="key in SUMMARY_QUOTAS" :key="key">
                  <ElIcon :style="{ color: QUOTA_META[key].color }"><component :is="QUOTA_META[key].icon" /></ElIcon>
                  <span>{{ QUOTA_META[key].label }}</span>
                  <b :class="{ 'is-up': isUp(plan, key) }">{{ formatAmount(key, plan.quotas[key]) }}</b>
                </li>
              </ul>
              <ul class="pc-plan__features">
                <li
                  v-for="key in PLAN_FEATURE_KEYS"
                  :key="key"
                  :class="{ 'is-off': !plan.features[key], 'is-new': plan.features[key] && current && !current.features[key] }"
                >
                  <ElIcon><Select v-if="plan.features[key]" /><Lock v-else /></ElIcon>
                  {{ FEATURE_META[key].label }}
                  <em v-if="plan.features[key] && current && !current.features[key]">新增</em>
                </li>
              </ul>
            </article>
          </div>
        </section>
      </template>
    </template>
  </div>
</template>

<style scoped lang="scss">
$primary: #4d6bfe;
$text: #1f2329;
$muted: #8a8f99;
$line: #eceff4;

.plan-center {
  /* 布局外层是 flex-column，auto 外边距会让元素缩成内容宽度，必须显式占满 */
  width: 100%;
  max-width: 1280px;
  margin: 0 auto;
  padding: 24px 24px 48px;
  color: $text;
  font-variant-numeric: tabular-nums;
}

.pc-card {
  background: #fff;
  border: 1px solid $line;
  border-radius: 18px;
  box-shadow:
    0 1px 2px rgb(31 45 61 / 3%),
    0 10px 30px -18px rgb(31 45 61 / 18%);
}

/* ---------- 头部 ---------- */
.pc-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 20px;

  &__title {
    display: flex;
    align-items: center;
    gap: 14px;
  }

  &__icon {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border-radius: 14px;
    background: linear-gradient(135deg, #5b7cff, #8a5cff);
    color: #fff;
    font-size: 24px;
    box-shadow: 0 8px 18px -8px rgb(77 107 254 / 60%);
  }

  h1 {
    margin: 0;
    font-size: 22px;
    font-weight: 700;
    letter-spacing: 0.2px;
  }

  p {
    margin: 4px 0 0;
    color: $muted;
    font-size: 13px;
  }
}

.pc-loading {
  padding: 28px;
}

.pc-error {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 12px;
  padding: 48px 24px;
  text-align: center;

  &__icon {
    display: grid;
    place-items: center;
    width: 56px;
    height: 56px;
    border-radius: 50%;
    background: #fef0f0;
    color: #f56c6c;
    font-size: 28px;
  }

  h2 {
    margin: 0;
    font-size: 15px;
    font-weight: 500;
    color: #606266;
  }
}

/* ---------- 提醒条 ---------- */
.pc-notice {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 12px 16px;
  margin-bottom: 16px;
  border-radius: 14px;
  font-size: 14px;
  border: 1px solid transparent;

  span {
    flex: 1;
  }

  &.is-warn {
    background: #fff8ec;
    border-color: #ffe4b5;
    color: #a86a10;
  }

  &.is-bad {
    background: #fff1f0;
    border-color: #ffccc7;
    color: #c0392b;
  }

  &__tag {
    flex: none;
    padding: 2px 10px;
    border-radius: 999px;
    background: rgb(255 255 255 / 70%);
    font-size: 12px;
    font-weight: 500;
  }
}

/* ---------- 当前套餐横幅 ---------- */
.pc-hero {
  position: relative;
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 28px 40px;
  padding: 32px 36px;
  border-radius: 22px;
  overflow: hidden;
  color: #fff;
  background:
    radial-gradient(900px 300px at 100% 0%, rgb(255 255 255 / 14%), transparent 60%),
    linear-gradient(118deg, #2b3bd6 0%, #4d6bfe 48%, #7c5cff 100%);
  box-shadow: 0 24px 50px -24px rgb(61 86 247 / 60%);

  &.is-warn {
    background:
      radial-gradient(900px 300px at 100% 0%, rgb(255 255 255 / 14%), transparent 60%),
      linear-gradient(118deg, #b4600e 0%, #e8902a 50%, #f5b35b 100%);
    box-shadow: 0 24px 50px -24px rgb(232 144 42 / 60%);
  }

  &.is-bad {
    background:
      radial-gradient(900px 300px at 100% 0%, rgb(255 255 255 / 12%), transparent 60%),
      linear-gradient(118deg, #5b6472 0%, #7b8696 55%, #9aa4b3 100%);
    box-shadow: 0 24px 50px -24px rgb(91 100 114 / 55%);
  }

  &--platform {
    background:
      radial-gradient(900px 300px at 100% 0%, rgb(255 255 255 / 14%), transparent 60%),
      linear-gradient(118deg, #0f766e 0%, #12b3a6 55%, #4fd1c5 100%);
    box-shadow: 0 24px 50px -24px rgb(18 179 166 / 60%);
  }

  &__glow {
    position: absolute;
    border-radius: 50%;
    pointer-events: none;
    filter: blur(2px);

    &--a {
      right: -80px;
      top: -120px;
      width: 320px;
      height: 320px;
      background: rgb(255 255 255 / 10%);
    }

    &--b {
      right: 160px;
      bottom: -160px;
      width: 260px;
      height: 260px;
      background: rgb(255 255 255 / 7%);
    }
  }

  &__watermark {
    position: absolute;
    right: 28px;
    bottom: -30px;
    font-size: 200px;
    color: rgb(255 255 255 / 7%);
    pointer-events: none;
  }

  &__main {
    position: relative;
    flex: 1 1 320px;
    min-width: 0;
  }

  &__eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 10px;
    border-radius: 999px;
    background: rgb(255 255 255 / 16%);
    font-size: 12px;
    font-weight: 500;
    letter-spacing: 0.3px;
  }

  &__dot {
    width: 3px;
    height: 3px;
    margin: 0 2px;
    border-radius: 50%;
    background: rgb(255 255 255 / 70%);
  }

  &__name {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    margin: 14px 0 0;
    font-size: 32px;
    font-weight: 700;
    letter-spacing: 0.3px;
    text-shadow: 0 2px 10px rgb(0 0 0 / 12%);
  }

  &__status {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 12px;
    border-radius: 999px;
    background: rgb(255 255 255 / 92%);
    color: #1f2329;
    font-size: 13px;
    font-weight: 600;
    text-shadow: none;

    i {
      width: 8px;
      height: 8px;
      border-radius: 50%;
      background: #22c55e;
      box-shadow: 0 0 0 3px rgb(34 197 94 / 20%);
    }
  }

  &.is-warn &__status i {
    background: #f59e0b;
    box-shadow: 0 0 0 3px rgb(245 158 11 / 20%);
  }

  &.is-bad &__status i {
    background: #ef4444;
    box-shadow: 0 0 0 3px rgb(239 68 68 / 20%);
  }

  &__desc {
    max-width: 560px;
    margin: 12px 0 0;
    color: rgb(255 255 255 / 82%);
    font-size: 14px;
    line-height: 1.7;
  }

  &__actions {
    display: flex;
    gap: 10px;
    margin-top: 22px;
  }

  &__btn {
    min-width: 104px;
    height: 38px;
    border: none;
    background: #fff;
    color: $primary;
    font-weight: 600;

    &:hover,
    &:focus {
      background: #f1f4ff;
      color: $primary;
    }

    &--ghost {
      background: rgb(255 255 255 / 16%);
      color: #fff;
      border: 1px solid rgb(255 255 255 / 40%);

      &:hover,
      &:focus {
        background: rgb(255 255 255 / 26%);
        color: #fff;
      }
    }
  }

  &__facts {
    position: relative;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 12px;
    flex: 0 1 520px;
    margin: 0;
  }
}

.pc-fact {
  padding: 16px 18px;
  border-radius: 16px;
  background: rgb(255 255 255 / 14%);
  border: 1px solid rgb(255 255 255 / 22%);
  backdrop-filter: blur(6px);

  dt {
    display: flex;
    align-items: center;
    gap: 6px;
    color: rgb(255 255 255 / 78%);
    font-size: 12px;
  }

  dd {
    margin: 8px 0 0;
    line-height: 1;

    strong {
      font-size: 30px;
      font-weight: 700;

      &.is-text {
        font-size: 18px;
        line-height: 30px;
      }
    }

    small {
      margin-left: 4px;
      color: rgb(255 255 255 / 78%);
      font-size: 13px;
    }
  }
}

/* ---------- 分区 ---------- */
.pc-section {
  margin-top: 32px;

  &__head {
    display: flex;
    align-items: baseline;
    gap: 12px;
    margin-bottom: 14px;

    h2 {
      position: relative;
      margin: 0;
      padding-left: 12px;
      font-size: 17px;
      font-weight: 700;

      &::before {
        content: '';
        position: absolute;
        left: 0;
        top: 3px;
        bottom: 3px;
        width: 4px;
        border-radius: 2px;
        background: linear-gradient(180deg, #5b7cff, #8a5cff);
      }
    }

    p {
      margin: 0;
      color: $muted;
      font-size: 13px;
    }
  }
}

/* ---------- 权益用量 ---------- */
.pc-groups {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
  gap: 16px;
}

.pc-group {
  padding: 20px 22px;

  &__head {
    padding-bottom: 14px;
    border-bottom: 1px dashed $line;

    h3 {
      margin: 0;
      font-size: 15px;
      font-weight: 600;
    }

    p {
      margin: 4px 0 0;
      color: $muted;
      font-size: 12px;
    }
  }

  &__rows {
    display: flex;
    flex-direction: column;
    gap: 18px;
    padding-top: 16px;
  }
}

.pc-quota {
  display: flex;
  gap: 12px;

  &__icon {
    display: grid;
    flex: none;
    place-items: center;
    width: 40px;
    height: 40px;
    border-radius: 12px;
    background: color-mix(in srgb, var(--c) 12%, #fff);
    color: var(--c);
    font-size: 20px;
  }

  &__body {
    flex: 1;
    min-width: 0;
  }

  &__top {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
  }

  &__label {
    font-size: 14px;
    font-weight: 500;
  }

  &__value {
    white-space: nowrap;

    strong {
      font-size: 18px;
      font-weight: 700;

      &.is-inf {
        font-size: 22px;
        line-height: 1;
        color: $primary;
      }
    }

    small {
      margin-left: 4px;
      color: $muted;
      font-size: 12px;
    }
  }

  &__hint {
    margin-top: 6px;
    color: #f56c6c;
    font-size: 12px;
  }

  &.is-full &__label {
    color: #f56c6c;
  }
}

.pc-bar {
  position: relative;
  height: 6px;
  margin-top: 10px;
  border-radius: 999px;
  background: #f0f2f7;
  overflow: hidden;

  i {
    display: block;
    height: 100%;
    border-radius: 999px;
    background: linear-gradient(90deg, #5b7cff, #8a5cff);
    transition: width 0.6s cubic-bezier(0.22, 1, 0.36, 1);
  }

  &.is-warn i {
    background: linear-gradient(90deg, #f5a623, #ff7a45);
  }

  &.is-bad i {
    background: linear-gradient(90deg, #ff6b6b, #f03e3e);
  }

  &.is-inf i {
    background: repeating-linear-gradient(135deg, #e3e8ff 0 8px, #eef1ff 8px 16px);
  }
}

/* ---------- 功能权益 ---------- */
.pc-features {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(236px, 1fr));
  gap: 14px;
}

.pc-feature {
  position: relative;
  display: flex;
  align-items: flex-start;
  gap: 12px;
  padding: 18px 16px 16px;
  transition:
    transform 0.2s,
    box-shadow 0.2s;

  &:hover {
    transform: translateY(-2px);
    box-shadow:
      0 1px 2px rgb(31 45 61 / 3%),
      0 16px 32px -18px rgb(31 45 61 / 28%);
  }

  &__icon {
    display: grid;
    flex: none;
    place-items: center;
    width: 42px;
    height: 42px;
    border-radius: 13px;
    background: linear-gradient(135deg, var(--c), color-mix(in srgb, var(--c) 70%, #fff));
    color: #fff;
    font-size: 21px;
    box-shadow: 0 8px 16px -8px color-mix(in srgb, var(--c) 70%, transparent);
  }

  &__text {
    flex: 1;
    min-width: 0;
  }

  &__label {
    padding-right: 56px;
    font-size: 14px;
    font-weight: 600;
  }

  &__desc {
    margin-top: 3px;
    color: $muted;
    font-size: 12px;
    line-height: 1.45;
  }

  &__state {
    position: absolute;
    top: 10px;
    right: 10px;
    display: inline-flex;
    align-items: center;
    gap: 3px;
    padding: 2px 7px;
    border-radius: 999px;
    background: #eafaf0;
    color: #1a9c57;
    font-size: 12px;
    font-weight: 500;
  }

  &.is-off {
    background: #fafbfc;

    .pc-feature__icon {
      background: #eef0f4;
      color: #b8bec9;
      box-shadow: none;
    }

    .pc-feature__label {
      color: #a8abb2;
    }

    .pc-feature__state {
      background: #f1f2f5;
      color: #a8abb2;
    }
  }
}

/* ---------- 套餐由普惠智巡统一管理 ---------- */
.pc-managed {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 18px 20px;
  padding: 28px 32px;
  background: linear-gradient(135deg, #f1fbfa 0%, #fff 55%);

  &.is-locked {
    background: linear-gradient(135deg, #fff5f3 0%, #fff 55%);
  }

  &__icon {
    display: grid;
    place-items: center;
    width: 64px;
    height: 64px;
    border-radius: 20px;
    background: linear-gradient(135deg, #0f9f94, #4fd1c5);
    color: #fff;
    font-size: 30px;
    box-shadow: 0 12px 24px -10px rgb(18 179 166 / 60%);
  }

  &.is-locked &__icon {
    background: linear-gradient(135deg, #7b8696, #9aa4b3);
    box-shadow: 0 12px 24px -10px rgb(91 100 114 / 55%);
  }

  &__text {
    min-width: 0;

    h3 {
      margin: 0;
      font-size: 16px;
      font-weight: 600;
    }

    p {
      margin: 6px 0 0;
      color: #606266;
      font-size: 13px;
      line-height: 1.7;
    }
  }

  &__lock {
    display: flex;
    align-items: center;
    gap: 6px;
    color: #c0392b !important;
    font-weight: 500;
  }

  &__meta {
    grid-column: 1 / -1;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: 10px;
    margin: 4px 0 0;
    padding-top: 18px;
    border-top: 1px dashed $line;

    div {
      padding: 10px 14px;
      border-radius: 12px;
      background: #f7f9fc;
    }

    dt {
      color: $muted;
      font-size: 12px;
    }

    dd {
      margin: 4px 0 0;
      font-size: 14px;
      font-weight: 600;

      small {
        margin-left: 6px;
        color: $muted;
        font-size: 11px;
        font-weight: 400;
      }

      &.is-on {
        color: #1a9c57;
      }

      &.is-off {
        color: #c0392b;
      }
    }
  }
}

/* ---------- 可选套餐 ---------- */
.pc-empty {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 20px;
  padding: 28px 32px;
  background: linear-gradient(135deg, #f6f8ff 0%, #fff 60%);

  &__icon {
    display: grid;
    flex: none;
    place-items: center;
    width: 64px;
    height: 64px;
    border-radius: 20px;
    background: linear-gradient(135deg, #5b7cff, #8a5cff);
    color: #fff;
    font-size: 30px;
    box-shadow: 0 12px 24px -10px rgb(77 107 254 / 60%);
  }

  &__text {
    flex: 1 1 320px;

    h3 {
      margin: 0;
      font-size: 16px;
      font-weight: 600;
    }

    p {
      margin: 6px 0 0;
      color: #606266;
      font-size: 13px;
      line-height: 1.6;
    }
  }
}

.pc-plans {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: 18px;
}

.pc-plan {
  position: relative;
  display: flex;
  flex-direction: column;
  padding: 26px 24px 22px;
  overflow: hidden;
  transition:
    transform 0.2s,
    box-shadow 0.2s,
    border-color 0.2s;

  &:hover {
    transform: translateY(-3px);
    border-color: #c7d2fe;
    box-shadow:
      0 1px 2px rgb(31 45 61 / 3%),
      0 24px 40px -22px rgb(77 107 254 / 35%);
  }

  &.is-recommended {
    border-color: #b9c6ff;
    background: linear-gradient(180deg, #f6f8ff 0%, #fff 140px);
  }

  &__ribbon {
    position: absolute;
    top: 18px;
    right: -34px;
    width: 130px;
    padding: 4px 0;
    transform: rotate(45deg);
    background: linear-gradient(90deg, #5b7cff, #8a5cff);
    color: #fff;
    font-size: 12px;
    font-weight: 600;
    text-align: center;
    letter-spacing: 1px;
    box-shadow: 0 4px 10px -4px rgb(77 107 254 / 60%);
  }

  &__head {
    h3 {
      margin: 0;
      font-size: 19px;
      font-weight: 700;
    }

    p {
      margin: 6px 0 0;
      min-height: 20px;
      color: $muted;
      font-size: 13px;
      line-height: 1.5;
    }
  }

  &__price {
    display: flex;
    align-items: baseline;
    gap: 4px;
    margin: 18px 0 16px;

    em {
      color: $primary;
      font-size: 18px;
      font-style: normal;
      font-weight: 600;
    }

    strong {
      color: $primary;
      font-size: 36px;
      font-weight: 800;
      line-height: 1;
      letter-spacing: -0.5px;

      &.is-free {
        font-size: 30px;
      }
    }

    small {
      color: $muted;
      font-size: 13px;
    }

    s {
      margin-left: 6px;
      color: #c0c4cc;
      font-size: 13px;
    }
  }

  &__action {
    height: 40px;
    font-weight: 600;
    background: linear-gradient(90deg, #5b7cff, #7c5cff);
    border: none;
    box-shadow: 0 10px 20px -10px rgb(77 107 254 / 70%);
  }

  &__quotas {
    margin: 20px 0 0;
    padding: 0;
    list-style: none;

    li {
      display: flex;
      align-items: center;
      gap: 8px;
      padding: 8px 0;
      font-size: 13px;
      border-bottom: 1px dashed $line;

      .el-icon {
        font-size: 15px;
      }

      span {
        flex: 1;
        color: #606266;
      }

      b {
        font-weight: 600;

        &.is-up {
          color: $primary;

          &::after {
            content: ' ↑';
            font-size: 11px;
          }
        }
      }
    }
  }

  &__features {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 6px 10px;
    margin: 16px 0 0;
    padding: 0;
    list-style: none;

    li {
      display: flex;
      align-items: center;
      gap: 5px;
      font-size: 12.5px;
      color: #3d434d;

      .el-icon {
        color: #1a9c57;
        font-size: 14px;
      }

      em {
        padding: 0 5px;
        border-radius: 999px;
        background: $primary;
        color: #fff;
        font-size: 10px;
        font-style: normal;
        line-height: 16px;
      }

      &.is-off {
        color: #c0c4cc;

        .el-icon {
          color: #d3d6dc;
        }
      }
    }
  }
}

@media (max-width: 640px) {
  .plan-center {
    padding: 16px 14px 40px;
  }

  .pc-hero {
    padding: 24px 20px;

    &__name {
      font-size: 26px;
    }

    &__watermark {
      display: none;
    }
  }
}
</style>
