<script setup lang="ts">
import { useRouter } from 'vue-router';
import { Checked, DocumentCopy, EditPen, List } from '@element-plus/icons-vue';

defineOptions({ name: 'HomeApprovalApps' });

defineProps<{
  todoCount?: number | null;
}>();

interface AppItem {
  key: string;
  title: string;
  route: string;
  color: string;
  icon: typeof List;
}

const router = useRouter();

const apps: AppItem[] = [
  {
    key: 'todo',
    title: '我的待办',
    route: '/approval-app/todo',
    color: '#14b8a6',
    icon: List,
  },
  {
    key: 'initiated',
    title: '我发起的',
    route: '/approval-app/initiated',
    color: '#3b82f6',
    icon: EditPen,
  },
  {
    key: 'done',
    title: '我的已办',
    route: '/approval-app/done',
    color: '#60a5fa',
    icon: Checked,
  },
  {
    key: 'cc',
    title: '抄送我的',
    route: '/approval-app/cc',
    color: '#38bdf8',
    icon: DocumentCopy,
  },
];

function open(route: string): void {
  router.push(route);
}
</script>

<template>
  <ElCard class="approval-apps card-wrapper" shadow="never">
    <template #header>
      <div class="approval-apps__header">审批应用</div>
    </template>
    <div class="approval-apps__grid">
      <button
        v-for="item in apps"
        :key="item.key"
        type="button"
        class="approval-apps__item"
        :style="{ '--accent': item.color }"
        @click="open(item.route)"
      >
        <span class="approval-apps__icon">
          <ElIcon :size="28">
            <component :is="item.icon" />
          </ElIcon>
        </span>
        <span class="approval-apps__title-row">
          <span class="approval-apps__title">{{ item.title }}</span>
          <span v-if="item.key === 'todo' && todoCount !== null" class="approval-apps__count">
            {{ todoCount }}
          </span>
        </span>
      </button>
    </div>
  </ElCard>
</template>

<style scoped lang="scss">
.approval-apps {
  &__header {
    font-size: 16px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  &__grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;

    @media (max-width: 992px) {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    @media (max-width: 576px) {
      grid-template-columns: 1fr;
    }
  }

  &__item {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 18px;
    min-height: 108px;
    padding: 20px 18px;
    border: 1px solid color-mix(in srgb, var(--accent) 18%, transparent);
    border-radius: 12px;
    background: color-mix(in srgb, var(--accent) 10%, #fff);
    cursor: pointer;
    transition:
      transform 0.18s ease,
      box-shadow 0.18s ease,
      border-color 0.18s ease;

    &:hover {
      transform: translateY(-2px);
      border-color: color-mix(in srgb, var(--accent) 40%, transparent);
      box-shadow: 0 8px 20px color-mix(in srgb, var(--accent) 16%, transparent);
    }
  }

  &__icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 48px;
    height: 48px;
    border-radius: 50%;
    color: #fff;
    background: var(--accent);
  }

  &__title-row {
    display: inline-flex;
    align-items: baseline;
    gap: 8px;
  }

  &__title {
    font-size: 15px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  &__count {
    font-size: 15px;
    font-weight: 700;
    color: #f56c6c;
    line-height: 1;
  }
}
</style>
