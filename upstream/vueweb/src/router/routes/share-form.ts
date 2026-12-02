import type { ElegantRoute } from '@elegant-router/types';

/** 表单分享页（Phase 3-2A mock：blank 布局、免登录） */
export const shareFormRoute: ElegantRoute = {
  name: 'share-form',
  path: '/share/form/:token',
  component: 'layout.blank$view.share_form',
  props: true,
  meta: {
    title: 'share-form',
    hideInMenu: true,
    constant: true,
  },
};
