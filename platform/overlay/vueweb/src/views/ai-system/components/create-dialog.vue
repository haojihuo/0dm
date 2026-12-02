<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import { resolveAiError } from '@/service/api/ai-generator';
import { createStudioSession } from '@/service/api/ai-studio';
import type { AiExpert } from '@/service/api/ai-expert';
import { fetchExperts } from '@/service/api/ai-expert';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { INDUSTRY_GROUPS } from '@/views/ai-studio/industry-templates';

/**
 * 新建 AI 生成的系统。
 *
 * 这一页里的「新建系统」只有 AI 这一条路：说一句需求，建个工作台会话，在新页签里
 * 改到满意再发布。手工搭建仍然在 CUBE 系统设置里，两边互不干涉。
 */
defineOptions({ name: 'AiSystemCreateDialog' });

const emit = defineEmits<{ created: [sessionId: number] }>();

const router = useRouter();

const visible = ref(false);
const submitting = ref(false);

const model = reactive({
  name: '',
  intent: '',
  /**
   * 交给哪位专家。三个状态后端行为不同：不选（undefined）= 让 AI 自己判断；
   * 选了某位 = 点名指定；选「不用专家」= 明确要通用生成。
   */
  expertId: undefined as number | undefined,
});

/** 下拉里「不用专家」这一项的值。ElOption 不收 null，只好用一个不可能的 id */
const NO_EXPERT = 0;

const experts = ref<AiExpert[]>([]);

const activeIndustry = ref(INDUSTRY_GROUPS[0].key);

const industryTemplates = computed(
  () => INDUSTRY_GROUPS.find((group) => group.key === activeIndustry.value)?.templates ?? [],
);

const canSubmit = computed(() => model.intent.trim().length >= 10);

function applyTemplate(prompt: string) {
  // 直接覆盖而不是追加：示例是一整段完整需求，拼在后面只会得到两套互相矛盾的描述
  model.intent = prompt;
}

function open() {
  model.name = '';
  model.intent = '';
  model.expertId = undefined;
  visible.value = true;

  if (!experts.value.length) {
    fetchExperts(true)
      .then((list) => {
        experts.value = list;
      })
      .catch(() => {});
  }
}

function close() {
  visible.value = false;
}

/** 建会话，然后在新页签里打开工作台：生成一套系统要来回改十几分钟，钉在独立页签里更省事 */
async function submit() {
  if (!canSubmit.value || submitting.value) return;

  submitting.value = true;
  try {
    const session = await createStudioSession({
      intent_text: model.intent.trim(),
      system_name: model.name.trim() || undefined,
      expert_id: model.expertId === NO_EXPERT ? null : model.expertId,
    });

    const href = router.resolve({
      name: 'ai-studio',
      query: { session: String(session.id) },
    }).href;

    window.open(href, '_blank');
    emit('created', session.id);
    close();
  } catch (error) {
    ElMessage.error(resolveAiError(error, '创建 AI 生成任务失败'));
  } finally {
    submitting.value = false;
  }
}

defineExpose({ open });
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="用 AI 生成系统"
    width="560px"
    :show-fullscreen="false"
    :close-on-click-modal="false"
    destroy-on-close
  >
    <div class="flex flex-col gap-12px">
      <ElInput
        v-model="model.name"
        placeholder="系统名称（可以留空，让 AI 起）"
        maxlength="50"
        clearable
      />

      <ElInput
        v-model="model.intent"
        type="textarea"
        :rows="6"
        resize="none"
        maxlength="2000"
        show-word-limit
        placeholder="说说这套系统要管什么业务、有哪些环节、谁审批。说得越具体，生成得越准。"
      />

      <ElSelect
        v-if="experts.length"
        v-model="model.expertId"
        placeholder="交给 AI 自动判断该由哪位专家来做"
        clearable
        @clear="model.expertId = undefined"
      >
        <ElOption :value="NO_EXPERT" label="不用专家，通用生成" />
        <ElOption v-for="item in experts" :key="item.id" :value="item.id" :label="item.name">
          <span>{{ item.name }}</span>
          <span class="ml-8px text-12px text-[var(--el-text-color-placeholder)]">
            {{ item.description }}
          </span>
        </ElOption>
      </ElSelect>

      <div>
        <p class="m-0 mb-8px text-12px text-[var(--el-text-color-secondary)]">
          不知道怎么写？挑个接近的行业，套一条再改
        </p>

        <div class="mb-8px flex flex-wrap gap-6px">
          <ElTag
            v-for="group in INDUSTRY_GROUPS"
            :key="group.key"
            class="cursor-pointer"
            size="small"
            :type="group.key === activeIndustry ? 'primary' : 'info'"
            :effect="group.key === activeIndustry ? 'dark' : 'plain'"
            @click="activeIndustry = group.key"
          >
            {{ group.name }}
          </ElTag>
        </div>

        <div class="flex flex-col gap-6px">
          <button
            v-for="template in industryTemplates"
            :key="template.title"
            type="button"
            class="example-line"
            @click="applyTemplate(template.prompt)"
          >
            <span class="mb-2px block font-600">{{ template.title }}</span>
            <span class="line-clamp-2 block text-[var(--el-text-color-secondary)]">
              {{ template.prompt }}
            </span>
          </button>
        </div>
      </div>

      <ElAlert type="info" :closable="false" show-icon>
        生成过程会在新页签里打开：确认需求、确认目录之后，字段、审批流和打印模板会自动配好，
        满意了再一键发布成真正的系统。发布后的系统由 AI 托管，只能回到工作台里改。
      </ElAlert>
    </div>

    <template #footer>
      <ElButton @click="close">取消</ElButton>
      <ElButton type="primary" :loading="submitting" :disabled="!canSubmit" @click="submit">
        开始生成
      </ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.example-line {
  padding: 8px 10px;
  font-size: 12px;
  line-height: 1.6;
  text-align: left;
  cursor: pointer;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
  color: var(--el-text-color-regular);

  &:hover {
    border-color: var(--el-color-primary-light-5);
    color: var(--el-color-primary);
  }
}
</style>
