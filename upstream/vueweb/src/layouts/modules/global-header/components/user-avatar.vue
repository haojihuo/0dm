<script setup lang="ts">
import { computed, watch } from 'vue';
import type { VNode } from 'vue';
import { storeToRefs } from 'pinia';
import type { RouteKey } from '@elegant-router/types';
import { useAuthStore } from '@/store/modules/auth';
import { useRouterPush } from '@/hooks/common/router';
import { useSvgIcon } from '@/hooks/common/icon';
import { resolveDisplayUserName } from '@/utils/display-user-name';
import { $t } from '@/locales';

defineOptions({ name: 'UserAvatar' });

const authStore = useAuthStore();
const displayUserName = computed(() => resolveDisplayUserName(authStore.userInfo));
const { certificationStatus, wechatServiceAccess } = storeToRefs(authStore);
const { routerPushByKey, toLogin } = useRouterPush();
const { SvgIconVNode } = useSvgIcon();

watch(
  () => authStore.isLogin,
  (loggedIn) => {
    if (loggedIn) {
      authStore.refreshCompanyCertMenu();
      authStore.refreshWechatServiceAccess();
    } else {
      certificationStatus.value = null;
      wechatServiceAccess.value = null;
    }
  },
  { immediate: true },
);

function loginOrRegister() {
  toLogin();
}

type DropdownKey = RouteKey | 'logout';

type DropdownOption = {
  key: DropdownKey;
  label: string;
  icon?: () => VNode;
  divided?: boolean;
};

const options = computed(() => {
  const opts: DropdownOption[] = [
    // 管理后台入口暂时隐藏，保留配置供后续恢复。
    // {
    //   label: $t('common.adminBackend'),
    //   key: 'user-center_admin-backend',
    //   icon: SvgIconVNode({ localIcon: 'user-admin-backend', fontSize: 18 }),
    // },
    {
      label: $t('common.userCenter'),
      key: 'user-center_personal-center',
      icon: SvgIconVNode({ localIcon: 'user-center', fontSize: 18 }),
    },
    {
      label: $t('common.enterpriseCert'),
      key: 'user-center_enterprise-cert',
      icon: SvgIconVNode({ localIcon: 'user-enterprise-cert', fontSize: 18 }),
    },
  ];

  if (wechatServiceAccess.value === 'edit') {
    opts.push({
      label: $t('common.wechatService'),
      key: 'user-center_wechat-service',
      icon: SvgIconVNode({ localIcon: 'wechat', fontSize: 18 }),
    });
  }

  opts.push(
    {
      label: $t('common.changePassword'),
      key: 'user-center_change-password',
      icon: SvgIconVNode({ localIcon: 'user-change-password', fontSize: 18 }),
    },
    {
      label: $t('common.logout'),
      key: 'logout',
      icon: SvgIconVNode({ localIcon: 'user-logout', fontSize: 18 }),
      divided: true,
    },
  );

  return opts;
});

function logout() {
  window.$messageBox
    ?.confirm($t('common.logoutConfirm'), $t('common.tip'), {
      confirmButtonText: $t('common.confirm'),
      cancelButtonText: $t('common.cancel'),
      type: 'warning',
    })
    .then(() => {
      authStore.logout().catch(() => undefined);
    });
}

function handleDropdown(key: DropdownKey) {
  if (key === 'logout') {
    logout();
    return;
  }

  routerPushByKey(key);
}
</script>

<template>
  <ElButton v-if="!authStore.isLogin" text @click="loginOrRegister">
    {{ $t('page.login.common.loginOrRegister') }}
  </ElButton>

  <ElDropdown class="px-14px" trigger="click" @command="handleDropdown">
    <template #dropdown>
      <ElDropdownMenu>
        <ElDropdownItem
          v-for="{ key, label, icon, divided } in options"
          :key="key"
          class="mx-4px my-1px rounded-6px"
          :icon="icon"
          :command="key"
          :divided="divided"
        >
          {{ label }}
        </ElDropdownItem>
      </ElDropdownMenu>
    </template>
    <div class="flex items-center">
      <SvgIcon local-icon="user-center" class="mr-5px text-icon-large" />
      <span class="text-16px font-medium">{{ displayUserName }}</span>
    </div>
  </ElDropdown>
</template>
