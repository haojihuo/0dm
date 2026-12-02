import type { ElegantConstRoute, ElegantRoute } from '@elegant-router/types';
import { approvalAppRoutePatches } from '@/views/approval-app/routes';
import { basicSettingsRoutePatches } from '@/views/basic-settings/routes';
import { cubeRoutePatches } from '@/views/cube/routes';
import { formDesignerRoutePatches } from '@/views/form-designer/routes';
import { aggregatePageRoutePatches } from '@/views/aggregate-page/routes';
import { dashboardPageRoutePatches } from '@/views/dashboard-page/routes';
import { formPrintRoutePatches } from '@/views/form-print/routes';
import { homeRoutePatches } from '@/views/home/routes';
import { loginRoutePatches } from '@/views/login/routes';
import { messageServiceRoutePatches } from '@/views/message-service/routes';
import { orgPermissionRoutePatches } from '@/views/org-permission/routes';
import { platformManageRoutePatches } from '@/views/platform-manage/routes';
import { userCenterRoutePatches } from '@/views/user-center/routes';
import { generatedRoutes } from '../elegant/routes';
import { layouts, views } from '../elegant/imports';
import { transformElegantRoutesToVueRoutes } from '../elegant/transform';
import {
  applyDataFactoryDesignerBlankRoute,
  applyFrameworkBlankLayout,
  applyLoginWechatCallbackBlankRoute,
  applyRouteMetaPatches,
  applyShareFormStandaloneRoute,
} from './patch';
import { exceptionRoutes } from './exception';
import { loginWechatCallbackRoute } from './login-wechat-callback';
import { shareFormRoute } from './share-form';
import {
  wechatBindCallbackRoute,
  wechatMemberBindCallbackRoute,
  weixinOaBindCallbackRoute,
} from './wechat-bind';

/**
 * 框架级 custom 路由（elegant 不会自动生成的特殊路由，需要写完整结构）
 */
const frameworkCustomRoutes: ElegantRoute[] = [
  ...exceptionRoutes,
  loginWechatCallbackRoute,
  shareFormRoute,
  wechatBindCallbackRoute,
  wechatMemberBindCallbackRoute,
  weixinOaBindCallbackRoute,
];

/**
 * 业务模块 meta 补丁（只含 name + meta，按 name 递归合并进路由骨架）
 *
 * path/component/children 一律以 src/router/elegant/routes.ts 自动生成的骨架为准。
 */
/** 业务模块 meta 补丁（按模块目录聚合，顺序与 src/views 业务模块一致） */
const moduleRoutePatches = [
  ...loginRoutePatches,
  ...homeRoutePatches,
  ...messageServiceRoutePatches,
  ...approvalAppRoutePatches,
  ...basicSettingsRoutePatches,
  ...cubeRoutePatches,
  ...formDesignerRoutePatches,
  ...formPrintRoutePatches,
  ...aggregatePageRoutePatches,
  ...dashboardPageRoutePatches,
  ...platformManageRoutePatches,
  ...orgPermissionRoutePatches,
  ...userCenterRoutePatches,
];

/** create routes when the auth route mode is static */
export function createStaticRoutes() {
  const constantRoutes: ElegantRoute[] = [];
  const authRoutes: ElegantRoute[] = [];

  const allRoutes = applyRouteMetaPatches(
    applyFrameworkBlankLayout(
      applyLoginWechatCallbackBlankRoute(
        applyShareFormStandaloneRoute(
          applyDataFactoryDesignerBlankRoute([...generatedRoutes, ...frameworkCustomRoutes]),
        ),
      ),
    ),
    moduleRoutePatches,
  );

  allRoutes.forEach((item) => {
    if (item.meta?.constant) {
      constantRoutes.push(item);
    } else {
      authRoutes.push(item);
    }
  });

  return {
    constantRoutes,
    authRoutes,
  };
}

/**
 * Get auth vue routes
 *
 * @param routes Elegant routes
 */
export function getAuthVueRoutes(routes: ElegantConstRoute[]) {
  return transformElegantRoutesToVueRoutes(routes, layouts, views);
}
