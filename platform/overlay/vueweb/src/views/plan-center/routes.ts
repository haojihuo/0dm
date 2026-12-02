import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 套餐中心的路由 meta 补丁。
 *
 * 路由骨架由 elegant 根据 src/views/plan-center/index.vue 自动生成：
 *   plan-center   一级菜单「套餐中心」（是否出现由网关 InjectPlanCenterMenu 决定，平台企业不出现）
 * i18nKey 置空直接用中文标题，不改 locale 文件。
 */
export const planCenterRoutePatches: RouteMetaPatch[] = [
  {
    name: 'plan-center',
    meta: {
      title: '套餐中心',
      i18nKey: null,
      localIcon: 'menu-package-config',
      order: 90,
    },
  },
];

export default planCenterRoutePatches;
