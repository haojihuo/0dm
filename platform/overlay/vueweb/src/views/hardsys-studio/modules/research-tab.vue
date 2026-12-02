<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElCheckbox, ElCollapse, ElCollapseItem, ElEmpty, ElMessage, ElTag, ElTooltip } from 'element-plus';
import {
  type HsResearchCardView,
  type HsResearchReport,
  type HsSourceRow,
  fetchHsReport,
  fetchHsResearch,
  hsErrorMessage,
  selectHsReport,
} from '@/service/api/hardsys';
import { renderMarkdown } from '@/views/ai-insight/utils/markdown';
import type { PmState } from '../composables/use-pm';

/**
 * 右栏「研究」：研究报告（五节 Markdown，[S#] 引用可悬停看来源）+ 建议采纳清单勾选 + 研究卡详情（问题 / 结论 / 引用）+ 来源表。
 */
const props = defineProps<{ systemId: number; pm: PmState; focusCard?: HsResearchCardView | null }>();

const report = ref<HsResearchReport | null>(null);
const cards = ref<HsResearchCardView[]>([]);
const sources = ref<HsSourceRow[]>([]);
const loading = ref(false);
const saving = ref(false);
const adopt = ref<Set<string>>(new Set());
const reject = ref<Set<string>>(new Set());
const activeCards = ref<string[]>([]);
const section = ref<'report' | 'cards' | 'sources'>('report');

async function load() {
  loading.value = true;
  try {
    const [r, rs] = await Promise.all([fetchHsReport(props.systemId), fetchHsResearch(props.systemId, true)]);
    report.value = r.report;
    cards.value = rs.cards;
    sources.value = rs.sources;
    adopt.value = new Set(r.report?.selections?.adopt_ids ?? []);
    reject.value = new Set(r.report?.selections?.reject_ids ?? []);
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '加载研究失败'));
  } finally {
    loading.value = false;
  }
}

watch(() => props.pm.signals.report, load, { immediate: true });
// 研究卡实时变化时同步（不重拉全部，只覆盖概览字段）
watch(
  () => props.pm.cards.value.map((c) => `${c.id}:${c.status}:${c.findings}`).join(','),
  () => {
    for (const live of props.pm.cards.value) {
      const i = cards.value.findIndex((c) => c.id === live.id);
      if (i >= 0) cards.value.splice(i, 1, { ...cards.value[i], ...live });
      else cards.value.push(live);
    }
  },
);
watch(
  () => props.focusCard?.id,
  (id) => {
    if (id) {
      section.value = 'cards';
      activeCards.value = [String(id)];
    }
  },
);

const sourceByRef = computed(() => {
  const m = new Map<string, { url: string; title: string | null; grade: string }>();
  for (const s of report.value?.data?.sources ?? []) m.set(s.ref, s);
  return m;
});
const sourceById = computed(() => new Map(sources.value.map((s) => [s.id, s])));

const reportHtml = computed(() => {
  if (!report.value) return '';
  const raw = renderMarkdown(report.value.markdown || '');
  return raw.replace(/\[(S\d{1,3})\]/g, (_, ref: string) => {
    const s = sourceByRef.value.get(ref);
    if (!s) return `<span class="hs-cite">${ref}</span>`;
    const title = (s.title || s.url).replace(/"/g, '&quot;');
    return `<a class="hs-cite" href="${s.url}" target="_blank" rel="noopener noreferrer" title="${title}">${ref}</a>`;
  });
});

function toggle(id: string, which: 'adopt' | 'reject', on: boolean) {
  const a = new Set(adopt.value);
  const r = new Set(reject.value);
  if (which === 'adopt') {
    on ? a.add(id) : a.delete(id);
    if (on) r.delete(id);
  } else {
    on ? r.add(id) : r.delete(id);
    if (on) a.delete(id);
  }
  adopt.value = a;
  reject.value = r;
}

async function saveSelection() {
  saving.value = true;
  try {
    await selectHsReport(props.systemId, [...adopt.value], [...reject.value]);
    ElMessage.success('已告诉 PM 您的取舍');
    await props.pm.nudge();
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '保存失败'));
  } finally {
    saving.value = false;
  }
}

const gradeTag: Record<string, { text: string; type: 'success' | 'primary' | 'warning' | 'info' | 'danger' }> = {
  official: { text: '官方', type: 'success' },
  gov: { text: '政府', type: 'success' },
  vendor: { text: '厂商', type: 'primary' },
  media: { text: '媒体', type: 'warning' },
  forum: { text: '论坛', type: 'info' },
  unknown: { text: '未知', type: 'info' },
};
const kindLabel: Record<string, string> = { standard: '标准', regulation: '法规', industry: '行业', competitor: '竞品', concept: '概念' };
</script>

<template>
  <div class="h-full flex flex-col">
    <div class="shrink-0 flex items-center gap-6px border-b border-#ebeef5 px-12px py-8px">
      <ElButton size="small" :type="section === 'report' ? 'primary' : 'default'" text bg @click="section = 'report'">报告{{ report ? ` v${report.version}` : '' }}</ElButton>
      <ElButton size="small" :type="section === 'cards' ? 'primary' : 'default'" text bg @click="section = 'cards'">研究卡 {{ cards.length }}</ElButton>
      <ElButton size="small" :type="section === 'sources' ? 'primary' : 'default'" text bg @click="section = 'sources'">来源 {{ sources.length }}</ElButton>
      <span class="flex-1" />
      <ElButton size="small" text :loading="loading" @click="load">刷新</ElButton>
    </div>

    <div v-loading="loading" class="min-h-0 flex-1 overflow-y-auto px-14px py-10px">
      <!-- 报告 -->
      <template v-if="section === 'report'">
        <ElEmpty v-if="!report" :description="pm.status.value === 'researching' ? '研究进行中，报告稍后生成' : '还没有研究报告'" />
        <template v-else>
          <div v-if="report.data?.adopt?.length" class="mb-12px rounded-8px border border-#e1f3d8 bg-#f0f9eb p-10px">
            <div class="mb-6px flex items-center justify-between">
              <span class="text-13px font-600">建议采纳清单（勾选后 PM 按您的取舍写计划书）</span>
              <ElButton size="small" type="success" plain :loading="saving" @click="saveSelection">保存取舍</ElButton>
            </div>
            <div v-for="a in report.data.adopt" :key="a.id" class="flex items-start gap-8px py-3px text-12px">
              <ElCheckbox :model-value="adopt.has(a.id)" size="small" @update:model-value="(v: any) => toggle(a.id, 'adopt', !!v)">采纳</ElCheckbox>
              <ElCheckbox :model-value="reject.has(a.id)" size="small" @update:model-value="(v: any) => toggle(a.id, 'reject', !!v)">不要</ElCheckbox>
              <div class="min-w-0 flex-1">
                <span class="font-500">{{ a.id }}</span> {{ a.item }}
                <span class="text-#909399">—— {{ a.reason }}</span>
                <ElTooltip v-for="c in a.cites" :key="c" :content="sourceByRef.get(c)?.title || sourceByRef.get(c)?.url || c" placement="top">
                  <a class="hs-cite" :href="sourceByRef.get(c)?.url" target="_blank" rel="noopener noreferrer">{{ c }}</a>
                </ElTooltip>
              </div>
            </div>
          </div>
          <div class="hs-report-md" v-html="reportHtml" />
        </template>
      </template>

      <!-- 研究卡 -->
      <template v-else-if="section === 'cards'">
        <ElEmpty v-if="!cards.length" description="还没有研究卡" />
        <ElCollapse v-else v-model="activeCards">
          <ElCollapseItem v-for="c in cards" :key="c.id" :name="String(c.id)">
            <template #title>
              <div class="flex items-center gap-8px">
                <ElTag size="small" effect="plain">{{ kindLabel[c.kind] ?? c.kind }}</ElTag>
                <span class="font-500">{{ c.term }}</span>
                <span class="text-12px text-#909399">结论 {{ c.verified }}/{{ c.findings }} · 检索 {{ c.searches }} · 读 {{ c.reads }} · {{ c.rounds }} 轮</span>
              </div>
            </template>
            <div v-if="c.summary" class="mb-8px rounded-6px bg-#f7f8fa p-8px text-12px leading-20px">{{ c.summary }}</div>
            <div class="mb-4px text-12px text-#909399">必须回答的问题</div>
            <ul class="m-0 mb-8px pl-16px text-12px leading-20px">
              <li v-for="(q, i) in c.questions ?? []" :key="i" :class="q.answered ? 'text-#303133' : 'text-#c0c4cc'">
                {{ q.answered ? '✓' : '○' }} {{ q.q }}
                <span v-if="q.answer" class="text-#67c23a">—— {{ q.answer }}</span>
              </li>
            </ul>
            <div class="mb-4px text-12px text-#909399">结论与引用</div>
            <div v-for="f in c.claims ?? []" :key="f.id" class="mb-6px rounded-6px border border-#ebeef5 p-8px text-12px">
              <div class="flex items-start gap-6px">
                <ElTag size="small" :type="f.verified ? 'success' : 'warning'" effect="plain">{{ f.verified ? '已互证' : '未互证' }}</ElTag>
                <span class="flex-1">{{ f.claim }}</span>
              </div>
              <div v-if="f.quote" class="mt-4px border-l-2 border-#dcdfe6 pl-8px text-#606266 italic">“{{ f.quote }}”</div>
              <div class="mt-4px flex flex-wrap gap-4px">
                <a v-for="sid in f.source_ids" :key="sid" class="hs-cite" :href="sourceById.get(sid)?.url" target="_blank" rel="noopener noreferrer" :title="sourceById.get(sid)?.title || ''">
                  {{ sourceById.get(sid)?.host || `#${sid}` }}
                </a>
              </div>
            </div>
          </ElCollapseItem>
        </ElCollapse>
      </template>

      <!-- 来源 -->
      <template v-else>
        <ElEmpty v-if="!sources.length" description="还没有被引用的来源" />
        <table v-else class="hs-src-table">
          <thead><tr><th>分级</th><th>标题 / 链接</th><th>站点</th><th>字数</th></tr></thead>
          <tbody>
            <tr v-for="s in sources" :key="s.id">
              <td><ElTag size="small" :type="gradeTag[s.grade]?.type ?? 'info'" effect="light">{{ gradeTag[s.grade]?.text ?? s.grade }}</ElTag></td>
              <td><a :href="s.url" target="_blank" rel="noopener noreferrer" class="text-#409eff">{{ s.title || s.url }}</a></td>
              <td class="text-#909399">{{ s.host }}</td>
              <td class="text-#909399">{{ s.length }}</td>
            </tr>
          </tbody>
        </table>
      </template>
    </div>
  </div>
</template>

<style scoped>
.hs-report-md {
  font-size: 13px;
  line-height: 1.7;
}
.hs-report-md :deep(h2) {
  font-size: 15px;
  margin: 16px 0 8px;
  padding-bottom: 4px;
  border-bottom: 1px solid #ebeef5;
}
.hs-report-md :deep(table) {
  border-collapse: collapse;
  width: 100%;
  font-size: 12px;
  margin: 8px 0;
}
.hs-report-md :deep(th),
.hs-report-md :deep(td) {
  border: 1px solid #ebeef5;
  padding: 4px 8px;
}
.hs-report-md :deep(th) {
  background: #f5f7fa;
}
:deep(.hs-cite),
.hs-cite {
  display: inline-block;
  padding: 0 5px;
  margin: 0 2px;
  border-radius: 4px;
  background: #f0f9eb;
  color: #67c23a;
  font-size: 11px;
  text-decoration: none;
}
.hs-src-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}
.hs-src-table th,
.hs-src-table td {
  border-bottom: 1px solid #ebeef5;
  padding: 6px 8px;
  text-align: left;
  vertical-align: top;
}
</style>
