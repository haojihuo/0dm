import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 写死系统（hardsys）的路由 meta 补丁。
 *
 * 路由骨架由 elegant 根据 src/views/hardsys/view、src/views/basic-settings/hardsys-settings 自动生成（构建时重生）：
 *   hardsys                         一级菜单「写死系统」（子项由 hardsys store 按已部署系统动态注入）
 *   hardsys_view                    iframe 容器页，?systemId=，multiTab：每个系统一个页签
 *   basic-settings_hardsys-settings 「基础设置 → 写死系统设置」
 *
 * 菜单是否出现由后端 /users/menu 决定（网关 InjectHardsysMenu 中间件追加），这里只补展示信息。
 * i18nKey 置空直接用中文标题，不改 locale 文件。
 */
export const hardsysRoutePatches: RouteMetaPatch[] = [
  {
    // 第 2 批：AI 产品经理工作台（views/hardsys-studio，顶层路由，blank 布局全屏，不进菜单）
    //   /hardsys-studio             新建页
    //   /hardsys-studio?systemId=N  工作台
    name: 'hardsys-studio',
    meta: {
      title: '写死系统工作台',
      i18nKey: null,
      hideInMenu: true,
      localIcon: 'menu-hardsys',
    },
  },
  {
    name: 'hardsys',
    meta: {
      title: '写死系统',
      i18nKey: null,
      localIcon: 'menu-hardsys',
      order: 7,
    },
  },
  {
    name: 'hardsys_view',
    meta: {
      title: '写死系统',
      i18nKey: null,
      localIcon: 'menu-hardsys',
      multiTab: true,
    },
  },
  {
    // 第 3 批：原型预览页（views/hardsys/preview，base 布局：真实侧栏 / 顶栏 + 横幅 + iframe 原型）
    //   /hardsys/preview?systemId=N&prototypeId=M；不进菜单，侧栏选中项由 hardsys store 的 previewItem 临时注入
    name: 'hardsys_preview',
    meta: {
      title: '原型预览',
      i18nKey: null,
      localIcon: 'menu-hardsys',
      hideInMenu: true,
      multiTab: true,
    },
  },
  {
    name: 'basic-settings_hardsys-settings',
    meta: {
      title: '写死系统设置',
      i18nKey: null,
      localIcon: 'menu-hardsys',
      order: 9,
    },
  },
];

export default hardsysRoutePatches;
