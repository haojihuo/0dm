import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 问卷管理的路由 meta 补丁。
 *
 * 路由骨架由 elegant 根据 src/views/survey/{list,template,stats}、src/views/survey-editor 自动生成（构建时重生）：
 *   survey                一级菜单「问卷管理」（是否出现由网关 InjectSurveyMenu 决定）
 *   survey_list           我的问卷
 *   survey_template       模板中心
 *   survey_stats          统计与答卷（?id=，不进菜单，multiTab：每份问卷一个页签）
 *   survey-editor         可视化编辑器（?id=，顶层路由，blank 布局全屏，见 patch.ts 的 BLANK_LAYOUT_ROUTE_NAMES）
 * i18nKey 置空直接用中文标题，不改 locale 文件。
 */
export const surveyRoutePatches: RouteMetaPatch[] = [
  {
    name: 'survey',
    meta: {
      title: '问卷管理',
      i18nKey: null,
      localIcon: 'menu-survey',
      order: 6,
    },
  },
  {
    name: 'survey_list',
    meta: {
      title: '我的问卷',
      i18nKey: null,
      localIcon: 'menu-survey',
    },
  },
  {
    name: 'survey_template',
    meta: {
      title: '模板中心',
      i18nKey: null,
      localIcon: 'menu-survey',
    },
  },
  {
    name: 'survey_stats',
    meta: {
      title: '问卷统计',
      i18nKey: null,
      localIcon: 'menu-survey',
      hideInMenu: true,
      activeMenu: 'survey_list',
      multiTab: true,
    },
  },
  {
    name: 'survey-editor',
    meta: {
      title: '问卷编辑器',
      i18nKey: null,
      localIcon: 'menu-survey',
      hideInMenu: true,
    },
  },
];

export default surveyRoutePatches;
