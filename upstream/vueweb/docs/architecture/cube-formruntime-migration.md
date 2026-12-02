# Cube + FormRuntime 当前架构说明

本文档说明 `src/views/cube/system-manage` 与 FormRuntime 的当前架构边界，供后续开发与 AI 助手参考。**内容以当前仓库代码为准**。

模块内简要说明见：`src/views/cube/system-manage/README.md`。

---

## 文档目标

本文档回答三个问题：

1. **为什么 Cube 使用 FormRuntime？** — 统一表单运行引擎，避免 Cube 自维护渲染体系与设计器漂移。
2. **当前代码如何组织？** — 分层目录、运行模式、适配层与页面职责。
3. **后续开发哪些边界不能破坏？** — 依赖方向、禁止回退旧控件、runtimeMode 来源等。

---

## 1. 整体架构

### 1.1 模块关系

```text
Form Designer
        |
        ↓
   FormSchema
        |
        ↓
   FormRuntime          ← 统一表单运行引擎
        |
        ↓
Cube System Manage
        |
        ├── data-manage    数据管理模式
        |
        ├── create-only    仅添加数据模式
        |
        └── share demo     分享 Demo（src/views/share）
```

**FormRuntime** 是统一表单运行引擎，负责字段渲染、校验、默认值、公式与联动。

**Cube System Manage** 是业务运行壳，负责页面模式、数据管理与业务流程编排。

| 层级 | 负责 | 不负责 |
|------|------|--------|
| FormRuntime | 字段渲染、控件逻辑、schema 运行态解释（registry / validate / 默认值） | 列表、路由、发布配置、实例 CRUD 编排 |
| Cube | 页面模式、左树、列表、弹框/页面编排、API、payload、回填 | 字段渲染、`field.type → component` 分支、表单校验实现 |

### 1.2 数据流

```text
发布配置（FormPublish.data_scope）
        ↓
system-manage（加载 FormSchema、决定 runtimeMode）
        ↓
FormRuntime（渲染 + 校验 + model）
        ↓
runtime/ 适配层（model 转换、payload 构建）
        ↓
实例 API（提交 / 列表 / 详情）
```

---

## 2. 迁移背景（历史）

### 2.1 迁移前：两套表单体系并存

Cube `system-manage` 历史上同时存在两条字段相关链路：

1. **设计器标准链路**：`fieldSchema` → FormRuntime（与表单设计器同源）。
2. **Cube 自维护 RowDialog 链路**：metadata builder + Cube 专用控件（`row-dialog-controls`、子表块、选择数据 picker 等）按 `field.type` 自行渲染。

### 2.2 存在的问题

- **字段定义重复**：同一 `fieldSchema` 在 FormRuntime 与 Cube metadata 各解释一遍，tabs/subform/可见性/只读语义易不一致。
- **Designer、Runtime、Cube 易漂移**：新字段需在 Designer、Runtime registry、Cube 控件多处同步。
- **维护成本高**：弹框 bug 需判断属于 FormRuntime 还是 Cube 自绘层。

### 2.3 迁移结论

**Cube 不再负责表单引擎能力。** 弹框与 create-only 页在 `fieldSchema.length > 0` 时统一走 FormRuntime；`fieldSchema` 为空时仅展示壳层，**不**回退旧控件渲染。

---

## 3. system-manage 目录结构

旧 `modules/` 目录已移除。当前结构如下：

```text
system-manage/
├── index.vue              入口：页面上下文、provide、runtimeMode 分发
├── components/            公共组件
│   ├── sidebar.vue        左侧栏目树
│   └── share-link-dialog.vue   分享链接弹框（Demo）
├── pages/
│   ├── data-manage/       数据管理模式
│   │   ├── index.vue      页面容器
│   │   ├── table.vue      列表、搜索、列设置
│   │   ├── dialog.vue     FormRuntime 弹框
│   │   └── components/    搜索栏、高级搜索
│   └── create-only/
│       └── index.vue      仅添加页 + 分享入口
├── runtime/               Cube ↔ FormRuntime 适配层
├── service/               页面状态与 API 服务
└── types.ts               模块类型定义
```

### 3.1 `index.vue`

入口组件：

- 调用 `useSystemManagePage()` 加载页面上下文
- `provide(systemManagePageKey, page)` 向子树注入状态
- 根据 `runtimeMode` 分发 `<CreateOnlyPage />` 或 `<DataManagePage />`

### 3.2 `pages/data-manage`

数据管理模式。用途：后台数据管理。

能力：

- 数据列表、搜索、分页、列设置
- 新增、编辑、查看、删除
- FormRuntime 弹框（`dialog.vue`）

### 3.3 `pages/create-only`

仅添加数据模式。用途：只允许新增数据。

能力：

- FormRuntime 整页渲染（`mode="create"`）
- 表单校验与提交
- 分享链接入口（`share-link-dialog.vue`）

### 3.4 `runtime/`

Cube 与 FormRuntime 之间的**适配层**（非 UI），职责：

- schema 解析（`field-schema-walker.ts`）
- model 转换（`form-runtime-adapter.ts`）
- payload 构建（`instance.ts`）
- 空 model / 详情回填（`dialog-values.ts`）
- Mock 持久化（`mock-persist.ts`）

### 3.5 `service/`

页面状态与业务服务：

- `use-system-manage-page.ts` — 页面主编排（列表、弹框、提交）
- `use-system-manage-api-data.ts` — 树、schema、实例 API
- `resolve-runtime-mode.ts` — `data_scope` → `runtimeMode`
- `system-manage-page-key.ts` — inject key

### 3.6 `components/`

跨运行模式共享的 UI 组件（侧栏、分享弹框等）。

---

## 4. Runtime Mode

`runtimeMode` **不保存到 FormSchema**。它是运行态派生值，避免在设计器 schema 中重复保存运行模式。

### 4.1 来源

发布配置 `FormPublish.data_scope`（由 `use-system-manage-api-data.ts` 加载，`resolve-runtime-mode.ts` 映射）。

### 4.2 映射规则

| data_scope | runtimeMode |
|------------|-------------|
| `add_only` | `create-only` |
| `manage_own` / `manage_dept` / `manage_all` | `data-manage` |

```text
add_only          →  create-only
manage_own        ↘
manage_dept        →  data-manage
manage_all        ↗
```

### 4.3 分发

`index.vue` 读取 `page.runtimeMode`，动态挂载对应 `pages/*` 组件。**不**为各模式注册独立路由；Elegant Router 仅暴露 `cube_system-manage` 单入口。

---

## 5. 字段与适配层架构

**`fieldSchema`（`PersistedFieldSchema[]`）是 Cube 字段数据的唯一来源**，来自表单定义 API，与表单设计器保存结构一致。

```text
fieldSchema（PersistedFieldSchema[]）
        |
        +---------------------------+---------------------------+
        |                           |                           |
        v                           v                           v
   FormRuntime              field-schema-walker          form-runtime-adapter
 （表单运行引擎）            （Cube 字段树解释层）         （Cube model ↔ Runtime model）
        |                           |
        |                           +-- payload / detail / 空 model / mock / 表格子表列
        v
  runtimeRegistry → Control 组件
```

| 组件 | 路径 | 角色 |
|------|------|------|
| FormRuntime | `@/views/form-designer/modules/runtime/form-runtime.vue` | 唯一表单引擎：渲染、校验、默认值、公式等 |
| Schema Walker | `runtime/field-schema-walker.ts` | 将扁平 `fieldSchema` 解释为 Cube 字段树 |
| Adapter | `runtime/form-runtime-adapter.ts` | `field.id` 与 `field.code \|\| id` 双 model 键映射 |

---

## 6. FormRuntime 职责

FormRuntime 是 **Cube 内唯一的表单引擎**（弹框 `dialog.vue`、create-only 页、分享页均复用）。

```text
页面壳 / StandardDialog
    ↓
FormRuntime（fieldSchema + v-model + scope + mode）
    ↓
RuntimeRenderer / RuntimeContainer（tabs、subform）
    ↓
RuntimeField → runtimeRegistry[field.type]
    ↓
Control 组件
```

FormRuntime 负责（`src/views/form-designer/modules/runtime/`）：

- 字段渲染与控件注册
- `required` / `readonly` / `disabled`（含 view 模式、公式字段只读）
- `validate()` 暴露给调用方
- 默认值、公式、relation 显隐、linkage

Cube **不** fork FormRuntime 核心；仅通过 `runtime/` adapter 做 model 键转换。

---

## 7. Schema Walker 职责

**文件：** `runtime/field-schema-walker.ts`

Schema Walker **不是 UI 层**。它统一解释 `fieldSchema`，输出 `CubeFieldSchemaNode` 树，供 Cube 数据路径复用。

| 能力 | 主要导出 |
|------|----------|
| 字段树构建 | `buildCubeFieldSchemaTree` |
| 遍历 | `walkCubeFieldSchema` |
| tabs / subform 结构 | 树节点上的 `tabsPaneFieldsByTabId`、`subformColumnFields` |
| 可见根字段判断 | `hasVisibleCubeFields` |
| 可持久化字段扁平化 | `flattenPersistableCubeFieldNodes`、`getPersistableCubeFieldNodesFromSchema` |
| 按 key 查找节点 | `findCubeFieldSchemaNodeByKey` |

**消费方：** `runtime/instance.ts`、`runtime/dialog-values.ts`、`runtime/mock-persist.ts`、`pages/data-manage/table.vue`、`service/use-system-manage-page.ts`。

---

## 8. Share Demo 状态

当前分享能力为 **Demo 阶段**（Phase 3-2A），入口在 create-only 页，落地页在 `src/views/share/`。

**已完成：**

- create-only 分享入口
- 分享链接弹框（`share-link-dialog.vue`）
- 分享地址生成（mock token + localStorage）
- `/share/form/:token` 分享页（blank 布局）
- FormRuntime 渲染与提交（复用 `runtime/*`）

**未完成：**

- 后端 token
- 分享数据表
- 权限控制
- 有效期
- 分享管理
- 匿名提交体系

后续真实分享能力从 **`src/views/share`** 模块继续扩展；system-manage 仅保留 create-only 入口。

---

## 9. 模块依赖原则

### 9.1 禁止的依赖方向

```text
FormRuntime / form-designer
        ↓
Cube 业务模块          ← 禁止
```

FormRuntime 是底层运行引擎，**不得** import `@/views/cube/*`。

### 9.2 允许的依赖方向

```text
form-designer/types
        ↑
        |
   Cube / share
```

共享运行态类型应定义在 **form-designer 层**，Cube 通过 re-export 或 alias 引用。

**示例：** `PersistedFileItem` 定义于 `form-designer/types/persisted-file.ts`；Cube 在 `types.ts` 中 `export type { PersistedFileItem as CubePersistedFileItem }`。FormRuntime 使用 `RuntimeFileItem` 别名，不依赖 Cube。

---

## 10. Model 双模型说明

RowDialog 与 create-only 仍维护两套 model，**有意分离，不要强行合并**。

### Runtime Model

| 项 | 说明 |
|----|------|
| 变量 | `runtimeDialogModel` / create-only 的 `runtimeModel` |
| 键 | `field.id` |
| 用途 | 绑定 FormRuntime `v-model` |
| 转换 | 打开/提交时经 `cubeModelToRuntimeModel` / `runtimeModelToCubeModel` |

### Cube Model

| 项 | 说明 |
|----|------|
| 变量 | `rowDialogModel` 等 |
| 键 | `resolveCubeFieldKey(field)` → **`code \|\| name \|\| id`** |
| 用途 | API payload、详情回填、Mock 表格行 |
| 构建 | `buildEmptyRowDialogModelFromSchema`、`mapDetailToDialogModel` 等 |

**转换层：** `runtime/form-runtime-adapter.ts`

---

## 11. 已删除的旧能力

以下文件与符号已从 `system-manage` 移除，**不得重新引入**：

| 已删除 | 说明 |
|--------|------|
| `system-manage-row-dialog-controls.vue` | 旧弹框字段控件集合 |
| `system-manage-subform-block.vue` | 旧子表 UI 块 |
| `system-manage-select-data-picker.vue` | 旧选择数据 picker |
| `createRowDialogField`（及同类 metadata builder） | 从 `fieldSchema` 外再建弹框字段树 |
| `rowDialogFields` / `rowDialogPersistableFields` | 已由 walker 替代 |
| `modules/` 目录 | 已拆分为 `pages/`、`runtime/`、`service/`、`components/` |

**删除原因：** 与 FormRuntime + Schema Walker 职责重叠，且导致多处语义不一致。

说明：`buildInstanceSubmitPayload(dialogFields, model)` 仍保留于 `runtime/instance.ts`，**仅用于 parity 单测**；生产提交使用 `buildInstanceSubmitPayloadFromSchema`。

---

## 12. 修改代码规范

### 12.1 新增字段能力时的正确路径

```text
Form Designer（属性 + fieldSchema 持久化）
        ↓
   fieldSchema
        ↓
   FormRuntime（registry + Control + 校验/默认值/公式）
        ↓
   runtime/ Schema Walker（若 Cube 需 payload/detail/model/mock/表格解释）
```

### 12.2 禁止在 Cube 中

- 新增 `field.type` switch 渲染或「按类型选组件」
- 新增 RowDialog Controls 组件目录
- 新增 parallel metadata builder
- 在 Cube 内复制 FormRuntime 的校验 / 默认值 / 公式逻辑
- 让 FormRuntime import Cube 业务模块

### 12.3 禁止重新引入的符号

- `createRowDialogField`
- `rowDialogFields`
- `rowDialogPersistableFields`（用 walker 导出替代）

---

## 13. 核心文件职责

| 文件 | 职责 |
|------|------|
| **`index.vue`** | 入口布局、provide、runtimeMode 分发 |
| **`pages/data-manage/dialog.vue`** | 弹框 UI 壳；条件挂载 FormRuntime；注册 validate；footer 提交/草稿 |
| **`pages/create-only/index.vue`** | create-only 整页 FormRuntime + 提交 + 分享入口 |
| **`runtime/field-schema-walker.ts`** | `fieldSchema` → Cube 字段树；payload/detail/model 共用遍历 |
| **`runtime/form-runtime-adapter.ts`** | Cube model ↔ Runtime model 双向转换 |
| **`runtime/instance.ts`** | 详情回填、提交 payload、列表行映射 |
| **`runtime/dialog-values.ts`** | 空 model、表格行合并、展示格式化 |
| **`runtime/mock-persist.ts`** | 无 API 时 Mock 表格写入 |
| **`service/use-system-manage-page.ts`** | 页面主编排：列表、弹框、提交、Mock 分支 |
| **`service/use-system-manage-api-data.ts`** | 树、schema、实例 API、runtimeMode 加载 |
| **`service/resolve-runtime-mode.ts`** | `data_scope` → `runtimeMode` |

---

## 14. 当前未处理事项

以下事项**暂不处理**。当前职责明确，不为了拆文件而拆；后续有明确业务需求再优化。

| 项 | 说明 |
|----|------|
| `use-system-manage-page.ts` 体积较大 | 单文件承载列表 + 弹框 + 搜索编排，改动需注意影响面 |
| `pages/data-manage/table.vue` 体积较大 | 表格、列设置、子表展开耦合在同一组件 |
| create-only 与 share 提交流程部分重复 | validate → adapter → instance → API 链路相似，Demo 阶段可接受 |

### 14.1 后续规划（刻意不做）

| 项 | 原因 |
|----|------|
| 在 FormRuntime 内扩展 Cube 专属「企业字段」 | 字段类型应先在 Designer + schema 定义 |
| 列表列完全 schema 化 | 与弹框迁移解耦，避免并行大改 |
| Cube 接入审批流 | 依赖表单与流程 schema 稳定 |
| Share 后端 token / 权限 / 有效期 | 待 share 模块 Phase 3-2B+ 单独推进 |

---

## 附录：关键路径速查

| 场景 | 调用链 |
|------|--------|
| 打开新增弹框 | `buildEmptyRowDialogModelFromSchema` → `cubeModelToRuntimeModel` → FormRuntime |
| 打开编辑弹框 | `mapDetailToDialogModel` → 同上 |
| data-manage 提交 | `FormRuntime.validate()` → `runtimeModelToCubeModel` → `buildInstanceSubmitPayloadFromSchema` → API |
| create-only 提交 | 同上（经 `createInstance`） |
| share 页提交 | 独立页面加载 schema → 同上（`saveFormInstance`） |
| 表格子表列 | `buildCubeFieldSchemaTree` + `findCubeFieldSchemaNodeByKey`（table.vue） |
| runtimeMode 解析 | `fetchFormPublish` → `pickPrimaryDataScope` → `resolveRuntimeMode` |

---

*文档维护：Cube 目录、运行模式或 FormRuntime 边界变更时，请同步更新本节与 `src/views/cube/system-manage/README.md`。*
