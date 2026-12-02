#!/usr/bin/env node
/**
 * 对上游仓库做最小改动（幂等）。
 *
 * 用法：
 *   node patch-upstream.mjs --newcube /opt/jdy2/newcube --vueweb /opt/jdy2/vueweb [--check]
 *
 * 为什么是脚本而不是 diff：每天 0 点 update.sh 会 `git reset --hard` 回上游，
 * 之后要把这几处小改动重新打上。按「锚点字符串」插入，锚点还在就能打，已经打过就跳过；
 * 锚点被上游改掉了就报错退出（非 0），让 update.sh 走回滚并把原因写进日志，
 * 而不是悄悄构建出一个少了入口的前端。
 *
 * 改动清单（也是「动了上游哪里」的权威答案）：
 *   newcube/backend/bootstrap/providers.php      +1 行：注册 AiBridgeServiceProvider
 *   vueweb/src/router/routes/patch.ts            +4 行：'ai-studio' / 'ai-insight' / 'weboffice' / 'report-view' 走 blank 布局
 *   vueweb/src/router/routes/index.ts            +2 行：引入并合并 aiSystemRoutePatches
 *   vueweb/src/views/basic-settings/cube-system/system-config/list.vue
 *                                                +8 行：「新建系统」左侧加「AI生成系统」渐变按钮
 *   vueweb/package.json                          +2 行：mammoth / pdfjs-dist（专家库解析 docx / pdf）
 *                                                +3 行：@vue-flow/core / background / controls（AI 小工具工作流画布）
 *   —— 写死系统（hardsys，第 1 批）——
 *   newcube/backend/bootstrap/providers.php      +1 行：注册 HardsysBridgeServiceProvider
 *   vueweb/src/router/routes/index.ts            +2 行：引入并合并 hardsysRoutePatches
 *   vueweb/src/store/modules/route/index.ts      +4 处：引入 useHardsysStore；rebuildMenusFromSource 里注入系统子菜单；
 *                                                      监听系统清单变化重建菜单；initAuthRoute 末尾加载清单
 *   vueweb/src/store/modules/route/shared.ts     +1 处：routeMenuKeyFromRoute 对 hardsys_view 按 systemId 选中侧栏项
 *   —— 写死系统（第 2 批）——
 *   vueweb/src/router/routes/patch.ts            +1 行：'hardsys-studio' 走 blank 布局（AI 产品经理工作台）
 *   —— 写死系统（第 3 批）——
 *   vueweb/src/store/modules/route/shared.ts     +1 处：routeMenuKeyFromRoute 对 hardsys_preview 也按 systemId 选中侧栏项
 *   —— 问卷管理（survey）——
 *   vueweb/src/router/routes/index.ts            +2 行：引入并合并 surveyRoutePatches
 *   vueweb/src/router/routes/patch.ts            +1 行：'survey-editor' 走 blank 布局（可视化编辑器）
 *   （网关侧 SurveyBridgeServiceProvider 由 AiBridgeServiceProvider::register() 注册，不再加 providers.php 锚点）
 *   —— 套餐中心（plan-center）——
 *   vueweb/src/router/routes/index.ts            +2 行：引入并合并 planCenterRoutePatches
 *   （网关 PlanCenterBridgeServiceProvider 同样由 AiBridgeServiceProvider 注册；company-service 用量接口挂在 BridgeCompanyServiceProvider）
 *   —— 身份桥（普惠智巡 ↔ 津点云，bridge-service）——
 *   newcube/services/users-service/bootstrap/providers.php   +1 行：注册 BridgeTokenServiceProvider（内部签 Token / 建企业接口）
 *   newcube/services/company-service/bootstrap/providers.php +1 行：注册 BridgeCompanyServiceProvider（内部按名搜企业接口）
 *   —— 微信小程序（vue_uniapp mp-weixin）——
 *   newcube/backend/app/Http/Controllers/Api/V1/AuthEngineController.php
 *                                                3 处：client 校验 in:pc,h5 → in:pc,h5,miniprogram（prelogin-session / login / wechat/login）
 *   newcube/services/users-service/app/Domain/Auth/AuthConstants.php
 *                                                +1 行：passwordAuthClients() 放行 miniprogram（账密登录 client 白名单）
 *   —— AI 小工具（ai-tools，第 1 批）——
 *   vueweb/src/views/form-designer/modules/runtime/runtime-field.vue
 *                                                +2 行：引入并在字段下方渲染 AiBindingBar（无绑定时不渲染）
 *   vueweb/src/views/form-designer/modules/properties/panels/component-properties-panel.vue
 *                                                +5 行：引入 PropAiBindings，属性面板加「AI 小工具」分组
 *   vueweb/src/router/routes/index.ts            +2 行：引入并合并 aiToolsRoutePatches（菜单由网关 InjectAiToolsMenu 注入）
 *   —— AI 小工具（第 4 批）——
 *   vueweb/.../data-manage/table.vue             +批量 AI 按钮 + AiToolBatchRunDialog
 *   vueweb/.../use-system-manage-page.ts         +导出 patchInstance
 * 其余全是新增文件，由 apply-overlay.sh 复制。
 */
import fs from 'node:fs';
import path from 'node:path';

const args = process.argv.slice(2);
function opt(name) {
  const i = args.indexOf(`--${name}`);
  return i >= 0 ? args[i + 1] : undefined;
}
const newcube = opt('newcube');
const vueweb = opt('vueweb');
const checkOnly = args.includes('--check');

let changed = 0;
let skipped = 0;
const failures = [];

function read(file) {
  return fs.readFileSync(file, 'utf8');
}

function write(file, text) {
  if (checkOnly) return;
  fs.writeFileSync(file, text, 'utf8');
}

/**
 * 在 anchor 之后（或之前）插入 insert。marker 存在即视为已打过。
 */
function patch({ file, marker, anchor, insert, before = false }) {
  if (!fs.existsSync(file)) {
    failures.push(`${file}: 文件不存在`);
    return;
  }
  const text = read(file);
  // 本地 Windows 检出可能是 CRLF，服务器是 LF；锚点和插入文本按文件实际换行符走
  if (text.includes('\r\n')) {
    anchor = anchor.replace(/\n/g, '\r\n');
    insert = insert.replace(/\n/g, '\r\n');
  }
  if (text.includes(marker)) {
    skipped++;
    console.log(`  = 已打过  ${file}`);
    return;
  }
  const idx = text.indexOf(anchor);
  if (idx < 0) {
    failures.push(`${file}: 找不到锚点 ${JSON.stringify(anchor)}（上游改了这一段，需要人工看一眼）`);
    return;
  }
  if (text.indexOf(anchor, idx + 1) >= 0) {
    failures.push(`${file}: 锚点出现了多次 ${JSON.stringify(anchor)}`);
    return;
  }
  const next = before
    ? text.slice(0, idx) + insert + text.slice(idx)
    : text.slice(0, idx + anchor.length) + insert + text.slice(idx + anchor.length);
  write(file, next);
  changed++;
  console.log(`  + 已打上  ${file}`);
}

/**
 * 把文件里 search 的全部出现替换成 replacement（幂等）。
 * replacement 必须包含 marker：文件里已有 marker 且不再有 search 即视为已打过；
 * 出现次数与 expect 不符（上游增删了同类片段）就报错，交给人看。
 */
function patchReplaceAll({ file, marker, search, replacement, expect }) {
  if (!fs.existsSync(file)) {
    failures.push(`${file}: 文件不存在`);
    return;
  }
  const text = read(file);
  const count = text.split(search).length - 1;
  if (count === 0 && text.includes(marker)) {
    skipped++;
    console.log(`  = 已打过  ${file}`);
    return;
  }
  if (count !== expect) {
    failures.push(`${file}: 片段 ${JSON.stringify(search)} 出现 ${count} 次，预期 ${expect} 次（上游改了这一段，需要人工看一眼）`);
    return;
  }
  write(file, text.split(search).join(replacement));
  changed++;
  console.log(`  + 已打上  ${file}（${count} 处）`);
}

// ---------- 网关（newcube/backend） ----------
if (newcube) {
  // 微信小程序：网关 AuthEngineController 对 client 的校验写死 in:pc,h5（prelogin-session / login / wechat/login 三处），
  // 要和 users-service 一起放行 miniprogram，否则请求在网关就被 422 拦下。
  patchReplaceAll({
    file: path.join(newcube, 'backend/app/Http/Controllers/Api/V1/AuthEngineController.php'),
    marker: "in:pc,h5,miniprogram'",
    search: "'client' => 'sometimes|nullable|string|in:pc,h5',",
    replacement: "'client' => 'sometimes|nullable|string|in:pc,h5,miniprogram',",
    expect: 3,
  });
  patch({
    file: path.join(newcube, 'backend/bootstrap/providers.php'),
    marker: 'AiBridgeServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\AiBridgeServiceProvider::class,',
  });
  // 写死系统：控制面透传 + 菜单注入
  patch({
    file: path.join(newcube, 'backend/bootstrap/providers.php'),
    marker: 'HardsysBridgeServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\HardsysBridgeServiceProvider::class,',
  });
  // 身份桥（bridge-service）：users-service 内部签 Token 接口 POST /api/v1/internal/bridge/issue-token
  patch({
    file: path.join(newcube, 'services/users-service/bootstrap/providers.php'),
    marker: 'BridgeTokenServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\BridgeTokenServiceProvider::class,',
  });
  // 身份桥（bridge-service）：company-service 内部按名搜企业接口 GET /api/v1/internal/bridge/companies（契约 v1.1 §4b）
  patch({
    file: path.join(newcube, 'services/company-service/bootstrap/providers.php'),
    marker: 'BridgeCompanyServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\BridgeCompanyServiceProvider::class,',
  });
  // 微信小程序（vue_uniapp mp-weixin）：账密登录放行 client=miniprogram。
  // 上游 AuthConstants 已定义 AUTH_CLIENT_MINIPROGRAM 常量并计入 authClients()，但 passwordAuthClients() 只有 pc / h5，
  // 小程序传 miniprogram 会 422「选中的client无效」。这里只往白名单里加一行，token 名即 auth:miniprogram，与 pc / h5 会话互不挤占。
  patch({
    file: path.join(newcube, 'services/users-service/app/Domain/Auth/AuthConstants.php'),
    marker: 'jdy2-overlay: miniprogram password login',
    anchor:
      '    public static function passwordAuthClients(): array\n' +
      '    {\n' +
      '        return [\n' +
      '            self::AUTH_CLIENT_PC,\n' +
      '            self::AUTH_CLIENT_H5,',
    insert: '\n            self::AUTH_CLIENT_MINIPROGRAM, // jdy2-overlay: miniprogram password login',
  });
}

// ---------- 前端（vueweb） ----------
if (vueweb) {
  // 1) 工作台与 AI 问数走 blank 布局（全屏新页签）。update.sh 每次 reset --hard 后重打，
  //    marker 取后加的那一行，老环境残留的 'ai-studio' 单行不会挡住补丁。
  patch({
    file: path.join(vueweb, 'src/router/routes/patch.ts'),
    marker: "'ai-insight',",
    anchor: 'const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n',
    insert: "  'ai-studio',\n  'ai-insight',\n",
  });
  //    WebOffice 在线文档页同样全屏；单独一条补丁，老环境里上一条已打过时这条照样能补上
  patch({
    file: path.join(vueweb, 'src/router/routes/patch.ts'),
    marker: "'weboffice',",
    anchor: 'const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n',
    insert: "  'weboffice',\n",
  });
  //    手机端报告页（Word 页脚二维码的落地页）同样全屏
  patch({
    file: path.join(vueweb, 'src/router/routes/patch.ts'),
    marker: "'report-view',",
    anchor: 'const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n',
    insert: "  'report-view',\n",
  });
  //    写死系统工作台（第 2 批，views/hardsys-studio）：扣子风格三栏，全屏
  patch({
    file: path.join(vueweb, 'src/router/routes/patch.ts'),
    marker: "'hardsys-studio',",
    anchor: 'const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n',
    insert: "  'hardsys-studio',\n",
  });

  // 2) 路由 meta 补丁：标题、不进菜单
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: 'aiSystemRoutePatches',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    insert: "import { aiSystemRoutePatches } from '@/views/ai-system/routes';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: '...aiSystemRoutePatches,',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...aiSystemRoutePatches,\n',
  });

  // 3) CUBE 系统设置右上角：「新建系统」左侧加「AI生成系统」（蓝紫渐变）。
  //    用 $router 和 <icon-local-…>（unplugin 自动注册）而不是在 <script> 里加 import，
  //    这样整处改动只是模板里一段连续插入。
  patch({
    file: path.join(vueweb, 'src/views/basic-settings/cube-system/system-config/list.vue'),
    marker: "name: 'ai-system'",
    anchor: `          <ElButton type="primary" class="shrink-0" @click="emit('create')">`,
    insert:
      `          <ElButton\n` +
      `            class="shrink-0"\n` +
      `            style="border: none; color: #fff; background: linear-gradient(135deg, #4f6bff 0%, #8b5cf6 100%)"\n` +
      `            @click="$router.push({ name: 'ai-system' })"\n` +
      `          >\n` +
      `            <icon-local-ai-sparkle class="mr-4px text-16px" />\n` +
      `            AI生成系统\n` +
      `          </ElButton>\n`,
    before: true,
  });

  // 4) 专家库解析 docx / pdf 的两个依赖
  patch({
    file: path.join(vueweb, 'package.json'),
    marker: '"mammoth"',
    anchor: '"dependencies": {\n',
    insert: '    "mammoth": "1.8.0",\n    "pdfjs-dist": "4.10.38",\n',
  });

  // 4b) AI 小工具「工作流」处理方式的画布（views/ai-tools/center/workflow）
  patch({
    file: path.join(vueweb, 'package.json'),
    marker: '"@vue-flow/core"',
    anchor: '"dependencies": {\n',
    insert: '    "@vue-flow/background": "1.3.2",\n    "@vue-flow/controls": "1.1.3",\n    "@vue-flow/core": "1.48.2",\n',
  });

  // ---------- 写死系统（hardsys） ----------
  // 5) 路由 meta 补丁：hardsys / hardsys_view / basic-settings_hardsys-settings
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: 'hardsysRoutePatches',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    insert: "import { hardsysRoutePatches } from '@/views/hardsys/routes';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: '...hardsysRoutePatches,',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...hardsysRoutePatches,\n',
  });

  // 6) 菜单：左侧栏「写死系统」的子项换成已部署系统清单（与 CUBE 动态子菜单同一套路）
  patch({
    file: path.join(vueweb, 'src/store/modules/route/index.ts'),
    marker: "from '../hardsys'",
    anchor: "import { useSystemConfigListStore } from '../system-config-list';",
    insert: "import { useHardsysStore } from '../hardsys';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/store/modules/route/index.ts'),
    marker: 'useHardsysStore().injectSubmenus(merged);',
    anchor: '      const merged = injectCubeSystemSubmenus(base, systemListStore.accessibleItems);\n',
    insert: '      useHardsysStore().injectSubmenus(merged);\n',
  });
  patch({
    file: path.join(vueweb, 'src/store/modules/route/index.ts'),
    marker: '() => useHardsysStore().items,',
    anchor: '  watch(\n    () => systemListStore.accessibleItems,\n',
    insert:
      '  watch(\n' +
      '    () => useHardsysStore().items,\n' +
      '    () => {\n' +
      '      rebuildMenusFromSource();\n' +
      '    },\n' +
      '    { deep: true },\n' +
      '  );\n',
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/store/modules/route/index.ts'),
    marker: 'void useHardsysStore().load();',
    anchor: '      await systemListStore.fetchAccessibleList();\n',
    insert: '      void useHardsysStore().load();\n',
  });

  // 7) 侧栏选中项：/hardsys/view?systemId=N 对应菜单 key `hardsys_view--N`
  patch({
    file: path.join(vueweb, 'src/store/modules/route/shared.ts'),
    marker: "name === 'hardsys_view'",
    anchor: '  const { hideInMenu, activeMenu } = route.meta;\n',
    insert:
      "  if (name === 'hardsys_view') {\n" +
      '    const hsid = route.query.systemId;\n' +
      "    if (hsid !== null && hsid !== undefined && String(hsid) !== '') {\n" +
      '      return `hardsys_view--${hsid}`;\n' +
      '    }\n' +
      '  }\n',
    before: true,
  });
  // 8) 第 3 批：原型预览页 /hardsys/preview?systemId=N 选中同一个侧栏项（hardsys store 的 previewItem 用的也是 hardsys_view--N）
  patch({
    file: path.join(vueweb, 'src/store/modules/route/shared.ts'),
    marker: "name === 'hardsys_preview'",
    anchor: '  const { hideInMenu, activeMenu } = route.meta;\n',
    insert:
      "  if (name === 'hardsys_preview') {\n" +
      '    const hsid = route.query.systemId;\n' +
      "    if (hsid !== null && hsid !== undefined && String(hsid) !== '') {\n" +
      '      return `hardsys_view--${hsid}`;\n' +
      '    }\n' +
      '  }\n',
    before: true,
  });

  // ---------- 问卷管理（survey） ----------
  // 9) 路由 meta 补丁：survey / survey_list / survey_template / survey_stats / survey-editor
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: 'surveyRoutePatches',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    insert: "import { surveyRoutePatches } from '@/views/survey/routes';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: '...surveyRoutePatches,',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...surveyRoutePatches,\n',
  });
  // 10) 可视化编辑器全屏（独立页签打开）
  patch({
    file: path.join(vueweb, 'src/router/routes/patch.ts'),
    marker: "'survey-editor',",
    anchor: 'const BLANK_LAYOUT_ROUTE_NAMES = new Set([\n',
    insert: "  'survey-editor',\n",
  });

  // ---------- 套餐中心（plan-center） ----------
  // 11) 路由 meta 补丁：plan-center（菜单由网关 InjectPlanCenterMenu 注入）
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: 'planCenterRoutePatches',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    insert: "import { planCenterRoutePatches } from '@/views/plan-center/routes';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: '...planCenterRoutePatches,',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...planCenterRoutePatches,\n',
  });

  // ---------- 平台「套餐配置」页：ai_traffic_quota 的文案改成「AI 额度（点 / 月）」 ----------
  // 12) 只能插不能改：在旧元素前插新元素，再用 HTML 注释把旧元素包起来（前插 "<!--"、后插 "-->"）。
  //     三处锚点在上游文件里都只出现一次；上游若改了这一段，patch 会报「找不到锚点」提醒人工看。
  const pkg = path.join(vueweb, 'src/views/platform-manage/package-config/index.vue');
  patch({
    file: pkg,
    marker: '<div class="module-title">AI 额度</div>',
    anchor: '<div class="module-title">流量</div>',
    insert: '<div class="module-title">AI 额度</div>\n                    <!-- jdy2 ai-quota title: ',
    before: true,
  });
  patch({
    file: pkg,
    marker: '<!-- /jdy2 ai-quota title -->',
    anchor: '<div class="module-title">流量</div>',
    insert: ' --><!-- /jdy2 ai-quota title -->',
  });
  patch({
    file: pkg,
    marker: 'ai_traffic_quota || 0 }} 点 / 月</span>',
    anchor: '<span>{{ form.quotas.ai_traffic_quota || 0 }} 额度</span>',
    insert: '<span>{{ form.quotas.ai_traffic_quota || 0 }} 点 / 月</span>\n                      <!-- jdy2 ai-quota meta: ',
    before: true,
  });
  patch({
    file: pkg,
    marker: '<!-- /jdy2 ai-quota meta -->',
    anchor: '<span>{{ form.quotas.ai_traffic_quota || 0 }} 额度</span>',
    insert: ' --><!-- /jdy2 ai-quota meta -->',
  });
  patch({
    file: pkg,
    marker: 'AI 额度（点 / 月）',
    anchor: '<div class="benefit-name">AI流量预留</div>',
    insert:
      '<div class="benefit-name">\n' +
      '                        AI 额度（点 / 月）\n' +
      '                        <div style="margin-top: 2px; font-size: 12px; font-weight: 400; line-height: 1.5; color: #8c8c8c">\n' +
      '                          1 点 ≈ 1,000 token（推理模型按倍率加权），覆盖 AI 生成 / 修改 / 示例数据 / 问数 / 报告，每月 1 日重置；\n' +
      '                          0 表示该套餐不含 AI；2000000000 表示不限\n' +
      '                        </div>\n' +
      '                      </div>\n' +
      '                      <!-- jdy2 ai-quota name: ',
    before: true,
  });
  patch({
    file: pkg,
    marker: '<!-- /jdy2 ai-quota name -->',
    anchor: '<div class="benefit-name">AI流量预留</div>',
    insert: ' --><!-- /jdy2 ai-quota name -->',
  });

  // ---------- AI 小工具（ai-tools，第 1 批） ----------
  // 13) 运行态：每个字段下方挂 AiBindingBar（字段 specialSettings.aiBindings 为空时不渲染任何东西）
  const runtimeField = path.join(vueweb, 'src/views/form-designer/modules/runtime/runtime-field.vue');
  patch({
    file: runtimeField,
    marker: 'ai-binding-bar.vue',
    anchor: "import { runtimeRegistry } from './runtime-registry';",
    insert: "\nimport AiBindingBar from '@/views/ai-tools/runtime/ai-binding-bar.vue';",
  });
  patch({
    file: runtimeField,
    marker: '<AiBindingBar',
    anchor: '<span v-else class="form-runtime-field--unknown">未知字段类型：{{ field.type }}</span>',
    insert: '\n  <AiBindingBar v-if="runtimeComponent" :field="field" :mode="mode" :value="resolvedModel" />',
  });
  // 14) 设计器：组件属性面板加「AI 小工具」分组（放在「字段关联」之前）
  const propsPanel = path.join(vueweb, 'src/views/form-designer/modules/properties/panels/component-properties-panel.vue');
  patch({
    file: propsPanel,
    marker: 'prop-ai-bindings.vue',
    anchor: "import PropSubformWidth from '../common/prop-subform-width.vue';",
    insert: "\nimport PropAiBindings from '@/views/ai-tools/designer/prop-ai-bindings.vue';\nimport { fieldSupportsAiBindings } from '@/views/ai-tools/shared/binding';",
  });
  patch({
    file: propsPanel,
    marker: '<PropAiBindings',
    anchor: '    <PropertySection v-if="showRelationSection" title="字段关联">',
    insert:
      '    <PropertySection v-if="fieldSupportsAiBindings(props.selectedField)" title="AI 小工具">\n' +
      '      <PropAiBindings :field="props.selectedField" :all-fields="props.allFields" :update-value="updateValue" />\n' +
      '    </PropertySection>\n\n',
    before: true,
  });
  // 16) 第 3 批 · 填写体检：form-runtime 提供「提交前」登记处，四个提交入口都会 await confirmUnfinishedRichTextUpload()，
  //     在它开头跑一遍登记的 AI 检查；返回 false 就拦下提交。没挂 before_submit 绑定时零开销。
  const formRuntime = path.join(vueweb, 'src/views/form-designer/modules/runtime/form-runtime.vue');
  patch({
    file: formRuntime,
    marker: 'use-ai-pre-submit',
    anchor: "import RuntimeFieldDescription from './runtime-field-description.vue';",
    insert: "\nimport { provideAiPreSubmit } from '@/views/ai-tools/runtime/use-ai-pre-submit';",
  });
  patch({
    file: formRuntime,
    marker: 'const aiPreSubmit = provideAiPreSubmit();',
    anchor: 'provide(RUNTIME_SCOPE_KEY, props.scope);\n',
    insert: 'const aiPreSubmit = provideAiPreSubmit();\n',
  });
  patch({
    file: formRuntime,
    marker: 'await aiPreSubmit.run()',
    anchor: 'async function confirmUnfinishedRichTextUpload(): Promise<boolean> {\n',
    insert: '  if (!(await aiPreSubmit.run())) return false;\n',
  });
  // 15) 路由 meta 补丁：ai-tools 小工具中心（菜单由网关 InjectAiToolsMenu 注入）
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: 'aiToolsRoutePatches',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    insert: "import { aiToolsRoutePatches } from '@/views/ai-tools/routes';\n",
    before: true,
  });
  patch({
    file: path.join(vueweb, 'src/router/routes/index.ts'),
    marker: '...aiToolsRoutePatches,',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...aiToolsRoutePatches,\n',
  });

  // 17) 第 4 批 · 列表批量跑 AI 小工具：CUBE 数据列表工具栏加按钮 + 对话框
  const cubeTable = path.join(vueweb, 'src/views/cube/system-manage/pages/data-manage/table.vue');
  patch({
    file: cubeTable,
    marker: 'batch-run-dialog',
    anchor: "import SystemManageAdvancedSearch from './components/advanced-search.vue';",
    insert: "\nimport AiToolBatchRunDialog from '@/views/ai-tools/runtime/batch-run-dialog.vue';",
  });
  patch({
    file: cubeTable,
    marker: '  patchInstance,',
    anchor: '  loadRowRuntimeModel,\n  getRowMongoId,\n',
    insert: '  patchInstance,\n',
  });
  // 暴露 page.patchInstance，供批量写回（marker 必须避开解构里已有的 patchInstance）
  patch({
    file: path.join(vueweb, 'src/views/cube/system-manage/service/use-system-manage-page.ts'),
    marker: 'jdy2: export patchInstance',
    anchor: '    createInstance,\n  };\n',
    insert: '    patchInstance, // jdy2: export patchInstance\n',
    before: true,
  });
  patch({
    file: cubeTable,
    marker: 'aiBatchVisible',
    anchor: 'const advancedSearchPopoverOpen = ref(false);\n',
    insert:
      "const aiBatchVisible = ref(false);\n" +
      "const aiBatchRows = computed(() => {\n" +
      "  const ids = new Set(selectedRowIds.value);\n" +
      "  return dynamicTableRows.value.filter((r) => ids.has(Number(r.id)));\n" +
      "});\n" +
      "const aiBatchFields = computed(() => (selectedFd.value?.schema?.fieldSchema || []) as PersistedFieldSchema[]);\n" +
      "function openAiBatch() {\n" +
      "  if (!selectedRowIds.value.length) {\n" +
      "    ElMessage.warning('请先勾选要处理的行');\n" +
      "    return;\n" +
      "  }\n" +
      "  aiBatchVisible.value = true;\n" +
      "}\n" +
      "async function aiBatchLoadDetail(mongoId: string) {\n" +
      "  const row = dynamicTableRows.value.find((r) => getRowMongoId(r) === mongoId);\n" +
      "  if (!row) return { root_values: {} };\n" +
      "  const model = await loadRowRuntimeModel(row);\n" +
      "  return { root_values: model };\n" +
      "}\n" +
      "async function aiBatchPatchRow(mongoId: string, rootValues: Record<string, unknown>) {\n" +
      "  await patchInstance({ mongo_instance_id: mongoId, root_values: rootValues, submit_mode: 'draft' });\n" +
      "}\n",
  });
  patch({
    file: cubeTable,
    marker: '批量 AI',
    anchor: '          批量打印\n        </ElButton>\n      </div>\n',
    insert:
      "        <ElButton\n" +
      "          class=\"runtime-btn runtime-btn--ghost\"\n" +
      "          :disabled=\"!selectedRowIds.length\"\n" +
      "          @click=\"openAiBatch\"\n" +
      "        >\n" +
      "          批量 AI\n" +
      "        </ElButton>\n",
  });
  patch({
    file: cubeTable,
    marker: 'v-model:visible="aiBatchVisible"',
    anchor: '    <FormPrintBatchPrintDialog\n',
    insert:
      "    <AiToolBatchRunDialog\n" +
      "      v-model:visible=\"aiBatchVisible\"\n" +
      "      :rows=\"aiBatchRows\"\n" +
      "      :fields=\"aiBatchFields\"\n" +
      "      :form-name=\"rightTitle\"\n" +
      "      :system-key=\"currentSystemId ? String(currentSystemId) : undefined\"\n" +
      "      :column-key=\"currentColumnId ? String(currentColumnId) : undefined\"\n" +
      "      :get-mongo-id=\"(row) => getRowMongoId(row as DynamicTableRow)\"\n" +
      "      :load-detail=\"aiBatchLoadDetail\"\n" +
      "      :patch-row=\"aiBatchPatchRow\"\n" +
      "      @done=\"refreshRows\"\n" +
      "    />\n",
    before: true,
  });
}

if (!newcube && !vueweb) {
  console.error('用法: node patch-upstream.mjs --newcube <dir> --vueweb <dir> [--check]');
  process.exit(2);
}

console.log(`patch-upstream: 新打 ${changed} 处，已打过 ${skipped} 处${checkOnly ? '（仅检查，未写入）' : ''}`);
if (failures.length) {
  console.error('patch-upstream 失败：');
  failures.forEach((f) => console.error(`  ! ${f}`));
  process.exit(1);
}
