import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 打印模板模块 meta 补丁
 *
 * 独立路由只跟随基础设置中的系统设置权限。
 */
export const formPrintRoutePatches: RouteMetaPatch[] = [
  {
    name: 'form-print',
    meta: {
      hideInMenu: true,
      activeMenu: 'basic-settings_cube-system',
      requiresServerMenu: true,
    },
  },
  {
    name: 'form-print_editor',
    meta: {
      hideInMenu: true,
      activeMenu: 'basic-settings_cube-system',
      requiresServerMenu: true,
    },
  },
];

export default formPrintRoutePatches;
