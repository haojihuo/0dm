import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 平台管理模块 meta 补丁
 *
 * 路由骨架由 elegant 根据 src/views/platform-manage 自动生成。
 */
export const platformManageRoutePatches: RouteMetaPatch[] = [
  {
    name: 'platform-manage',
    meta: {
      localIcon: 'menu-platform-manage',
    },
  },
  {
    name: 'platform-manage_package-config',
    meta: {
      localIcon: 'menu-package-config',
      requiresServerMenu: true,
    },
  },
  {
    name: 'platform-manage_customer-manage',
    meta: {
      localIcon: 'menu-customer-manage',
      requiresServerMenu: true,
    },
  },
  {
    name: 'platform-manage_contract-list',
    meta: {
      hideInMenu: true,
      activeMenu: 'platform-manage_customer-manage',
      requiresServerMenu: true,
    },
  },
  {
    name: 'platform-manage_enterprise-audit',
    meta: {
      localIcon: 'menu-enterprise-audit',
      requiresServerMenu: true,
    },
  },
  {
    name: 'platform-manage_product-listing',
    meta: {
      localIcon: 'menu-product-listing',
      requiresServerMenu: true,
    },
  },
  {
    name: 'platform-manage_push-message-manage',
    meta: {
      localIcon: 'menu-message-push',
      requiresServerMenu: true,
    },
  },
];

export default platformManageRoutePatches;
