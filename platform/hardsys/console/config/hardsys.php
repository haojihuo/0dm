<?php

/*
 * 写死系统（hardsys）控制面配置。
 * 端口约定：控制面 nginx 9301、网关 9302、php-fpm 9303、沙箱宿主端口 9310~9399（只绑 127.0.0.1）。
 */
return [
    'public_base' => (string) env('HARDSYS_PUBLIC_BASE', 'http://114.66.45.215:5174'),
    'gateway_url' => (string) env('GATEWAY_URL', 'http://127.0.0.1:8081'),
    // 评测用例目录（仓库里的 hardsys/evals；服务器上 /opt/jdy2/hardsys/evals）
    'evals_path' => (string) env('HARDSYS_EVALS_PATH', dirname(__DIR__, 2).'/evals'),

    'sandbox' => [
        // podman（开发期本机 rootless）| null（测试用假 runner）
        'driver' => (string) env('SANDBOX_DRIVER', 'podman'),
        'podman_bin' => (string) env('SANDBOX_PODMAN_BIN', 'podman'),
        // rootless 运行用户与其 XDG_RUNTIME_DIR；控制面进程本身应以该用户运行，这里只用于补环境变量
        'run_user' => (string) env('SANDBOX_RUN_USER', 'jdy2-hs'),
        'runtime_dir' => (string) env('SANDBOX_RUNTIME_DIR', '/run/user/1000'),
        'publish_host' => (string) env('SANDBOX_PUBLISH_HOST', '127.0.0.1'),
        'port_min' => (int) env('SANDBOX_PORT_MIN', 9310),
        'port_max' => (int) env('SANDBOX_PORT_MAX', 9399),
        // 所有沙箱合计上限（保护同机现网）：机器 32 核 / 62 GB 的一半
        'total_cpu_cores' => (float) env('SANDBOX_TOTAL_CPU', 16),
        'total_memory_mb' => (int) env('SANDBOX_TOTAL_MEMORY_MB', 24576),
        // 单沙箱默认（套餐「1C/2G」）
        'default_cpus' => (float) env('SANDBOX_DEFAULT_CPUS', 1),
        'default_memory_mb' => (int) env('SANDBOX_DEFAULT_MEMORY_MB', 2048),
        'default_pids_limit' => (int) env('SANDBOX_DEFAULT_PIDS', 512),
        'default_image' => (string) env('SANDBOX_DEFAULT_IMAGE', 'docker.io/library/alpine:3.20'),
        // 容器网络：none = 完全无网（默认）；后续 base-kit 容器用专用网络只通网关
        'default_network' => (string) env('SANDBOX_DEFAULT_NETWORK', 'none'),
        'command_timeout' => (int) env('SANDBOX_COMMAND_TIMEOUT', 120),
        'name_prefix' => 'hs-',
        // 用户命名空间：容器 uid 10001 = 宿主 jdy2-hs，工作区 / socket 目录权限内外一致（空串 = 不传）
        'userns' => (string) env('SANDBOX_USERNS', 'keep-id:uid=10001,gid=10001'),
    ],

    // 平台网关 → 控制面的透传信任：bridge 带 X-HS-Bridge-Token；为空则只靠 127.0.0.1 隔离（与 ai-service 一样）
    'bridge_token' => (string) env('HS_BRIDGE_TOKEN', ''),

    // 平台微服务（控制面 / 网关代为调用，带 X-Company-Id / X-User-Id；与 ai-service CompanyProbe 同一套）
    'platform' => [
        'company_url' => rtrim((string) env('ATOMIC_COMPANY_URL', 'http://127.0.0.1:9207'), '/'),
        'users_url' => rtrim((string) env('ATOMIC_USERS_URL', 'http://127.0.0.1:9206'), '/'),
        'cache_ttl' => (int) env('HS_PLATFORM_CACHE_TTL', 60),
    ],

    // 写死系统网关（对外入口）：/hs/{slug}/**，nginx auth_request 到控制面
    'gateway' => [
        'path_prefix' => '/hs',
        'cookie_prefix' => 'hs_sess_',
        'session_ttl' => (int) env('HS_SESSION_TTL', 8 * 3600),      // 系统会话（秒）
        'code_ttl' => (int) env('HS_CODE_TTL', 90),                  // 一次性入场码（秒）
        'sign_ttl' => (int) env('HS_SIGN_TTL', 300),                 // 身份头签名有效期（秒）
        // 沙箱内 SDK 访问网关的 unix socket（nginx 监听）；宿主目录整个挂进容器
        'socket_dir' => (string) env('HS_GATEWAY_SOCKET_DIR', '/run/jdy2-hs/gw'),
        'socket_name' => 'gateway.sock',
    ],

    // 部署
    'deploy' => [
        'workspaces_path' => (string) env('HS_WORKSPACES_PATH', '/opt/jdy2/hardsys/workspaces'),
        'runtime_image' => (string) env('HS_RUNTIME_IMAGE', 'localhost/jdy2-hs-runtime:php8.3'),
        // 容器内 php -S 监听的回环端口（容器 --network none，不发布端口）
        'container_port' => 8080,
        // 入口 unix socket：容器里 socat 在 {web_socket_dir}/{slug}/app.sock 上监听，宿主 nginx proxy_pass 它
        'web_socket_dir' => (string) env('HS_WEB_SOCKET_DIR', '/run/jdy2-hs/web'),
        'web_socket_name' => 'app.sock',
        // 等沙箱 /healthz 通过的秒数（首次 migrate 可能慢）
        'health_timeout' => (int) env('HS_HEALTH_TIMEOUT', 90),
        // 沙箱内 MySQL 走 unix socket（宿主 systemd-socket-proxyd → 127.0.0.1:3306），目录整个挂进容器
        'db_socket_dir' => (string) env('HS_DB_SOCKET_DIR', '/run/jdy2-hs/db'),
        'db_socket_name' => 'mysql.sock',
        // 建库建号用的 MySQL 管理账号（只对 jdy2\_hs\_% 有权，见 10-hardsys.sh）
        'db_admin_user' => (string) env('HS_DB_ADMIN_USER', ''),
        'db_admin_pass' => (string) env('HS_DB_ADMIN_PASS', ''),
        'db_host' => (string) env('HS_DB_HOST', '127.0.0.1'),
        'db_prefix' => 'jdy2_hs_',
        // 系统库账号允许的来源：经 socket 中继进来的是 127.0.0.1，MySQL 未开 skip_name_resolve 时显示为 localhost，两个都建
        'db_grant_hosts' => ['127.0.0.1', 'localhost'],
        // 系统库账号的认证插件：经 socket 中继时 caching_sha2_password 的「安全通道」判断两端不一致会 1045，用 native
        'db_auth_plugin' => (string) env('HS_DB_AUTH_PLUGIN', 'mysql_native_password'),
        // 容器内挂载点（base-kit 以此为约定）
        'mount_app' => '/app',
        'mount_gw' => '/run/hs/gw',
        'mount_db' => '/run/hs/db',
        'mount_web' => '/run/hs/web',
    ],

    // 第 3 批：设计级原型
    'proto' => [
        // base-kit 前端壳（原型以它为底：拷 src/ + 配置，node_modules 用符号链接）
        'base_kit_web' => (string) env('HS_BASE_KIT_WEB', '/opt/jdy2/hardsys/base-kit/web'),
        // 截图 / lint 工具目录（tools/shoot.mjs、tools/proto-lint.mjs、playwright 依赖）
        'tools_path' => (string) env('HS_PROTO_TOOLS', '/opt/jdy2/hardsys/tools'),
        // 津点云真页面基线截图（list / form / board 三张，给打分模型做「像不像」参照；缺了就只按文字描述评）
        'baseline_path' => (string) env('HS_PROTO_BASELINE', '/opt/jdy2/hardsys/proto/baseline'),
        'pnpm_bin' => (string) env('HS_PNPM_BIN', 'pnpm'),
        'build_timeout' => (int) env('HS_PROTO_BUILD_TIMEOUT', 300),
        // 截图容器：Playwright 官方镜像（带 Chromium），--network none，只读挂 dist + tools
        'shot_image' => (string) env('HS_PROTO_SHOT_IMAGE', 'mcr.microsoft.com/playwright:v1.49.0-noble'),
        'shot_timeout' => (int) env('HS_PROTO_SHOT_TIMEOUT', 240),
        'shot_width' => 1440,
        'shot_height' => 900,
        // 判分：相似度 / 可用性平均 ≥ min_score 算达标；否则看图改，最多 max_rounds 轮
        'min_score' => (float) env('HS_PROTO_MIN_SCORE', 0.75),
        'max_rounds' => (int) env('HS_PROTO_MAX_ROUNDS', 3),
        // 时间预算（秒）：任务跑到这个时长后不再开新的修正轮，按当前版本交付（一轮修正实测约 25 分钟；job 超时 7200）
        'time_budget' => (int) env('HS_PROTO_TIME_BUDGET', 4200),
        // 构建报错回喂模型修的轮数
        'max_build_fixes' => (int) env('HS_PROTO_MAX_BUILD_FIXES', 2),
        // 页面生成并行度（每页一次模型调用）；v3 真跑 8 页并行 2 约 22 分钟，提到 3
        'concurrency' => (int) env('HS_PROTO_CONCURRENCY', 3),
        // 页面生成 / 回修的思考强度与输出上限（effort 空串 = 用阶段默认 high；glm / kimi-k3 只认 low|high|max，medium 会被映射成 low）
        'page_effort' => (string) env('HS_PROTO_PAGE_EFFORT', ''),
        'page_max_tokens' => (int) env('HS_PROTO_PAGE_MAX_TOKENS', 24000),
        // 并行子进程（一页一个）的超时：glm-5.3-flash 一页 1~4 分钟，截断重试再翻倍
        'page_timeout' => (int) env('HS_PROTO_PAGE_TIMEOUT', 900),
    ],

    // 第 4 批 a：代码生成流水线（已批准原型 → base-kit + 业务代码 → 自检 → 沙箱 → 版本）
    'pipeline' => [
        // base-kit 根（vendor 由 10-hardsys.sh 以 jdy2-hs 装好，装配时硬链接进工作区；web/node_modules 与原型共用）
        'base_kit' => (string) env('HS_BASE_KIT', '/opt/jdy2/hardsys/base-kit'),
        // 样板（提示词里的范例：samples/safety 的控制器 / 路由 / 模型 / 迁移 / 测试 / 页面）
        'samples_path' => (string) env('HS_SAMPLES_PATH', '/opt/jdy2/hardsys/samples'),
        'php_bin' => (string) env('HS_PHP_BIN', 'php'),
        'git_bin' => (string) env('HS_GIT_BIN', 'git'),
        'cp_bin' => (string) env('HS_CP_BIN', 'cp'),
        // 整条流水线的时间预算（秒）：超了就不再开新步骤，标 failed（worker --timeout 7200 已够）
        'time_budget' => (int) env('HS_PIPELINE_TIME_BUDGET', 5400),
        // 心跳超过这么多分钟没动 → 工作台标 stuck（沙箱与日志保留，可从这一步重跑）
        'stuck_minutes' => (int) env('HS_PIPELINE_STUCK_MINUTES', 15),
        // 自检失败后回修的最大轮数（每轮模型逐级升级：deepseek-flash → kimi-k2.7-code-highspeed → glm-5.3）
        'max_repairs' => (int) env('HS_PIPELINE_MAX_REPAIRS', 2),
        // 后端按实体 / 前端按页并行生成的并发
        'concurrency' => (int) env('HS_PIPELINE_CONCURRENCY', 2),
        'unit_timeout' => (int) env('HS_PIPELINE_UNIT_TIMEOUT', 900),
        'unit_max_tokens' => (int) env('HS_PIPELINE_UNIT_MAX_TOKENS', 32000),
        // 子进程超时（秒）：php -l / pint / vue-tsc / vite / phpunit / git
        'build_timeout' => (int) env('HS_PIPELINE_BUILD_TIMEOUT', 600),
        'test_timeout' => (int) env('HS_PIPELINE_TEST_TIMEOUT', 600),
        // 冒烟：沙箱 healthz 等待 + 每个接口的请求超时
        'smoke_health_timeout' => (int) env('HS_PIPELINE_SMOKE_HEALTH_TIMEOUT', 120),
        'smoke_timeout' => (int) env('HS_PIPELINE_SMOKE_TIMEOUT', 10),
    ],

    // 企业 AI 额度：模型调用记进 ai-service 的账本（与 AI 生成系统 / 问数同一本账），动作开始前问 ai-service 判额
    'billing' => [
        'ai_service_url' => rtrim((string) env('ATOMIC_AI_URL', 'http://127.0.0.1:9213'), '/'),
        // 与 ai-service .env 的 AI_INTERNAL_TOKEN 同值（10-hardsys.sh 会从 /opt/jdy2/ai-service/.env 抄过来）；为空 = 不记账、不判额
        'internal_token' => (string) env('AI_INTERNAL_TOKEN', ''),
        'enabled' => filter_var(env('HS_USAGE_REPORT', true), FILTER_VALIDATE_BOOL),
        // false = 只记账不拦（公测前期拿真实分布用）；true = 套餐额度 0 → 403、用完 / 起步余额不够 → 409
        'enforce' => filter_var(env('HS_QUOTA_ENFORCE', true), FILTER_VALIDATE_BOOL),
        'timeout' => (int) env('HS_BILLING_TIMEOUT', 5),
        // 动作开始前要求的最低余额（点）：一次研究 + 计划书实测 ~100~300 点、一版原型 ~200~600 点（思考模型 ×2 后）；先拍、跑两套系统后按真实分布改
        'min_points' => [
            'pm' => (float) env('HS_QUOTA_MIN_PM', 50),
            'proto' => (float) env('HS_QUOTA_MIN_PROTO', 100),
            'pipeline' => (float) env('HS_QUOTA_MIN_PIPELINE', 300),
        ],
    ],

    'plans' => [
        // 套餐口（现在默认全开，字段先留）
        'tiers' => [
            'light' => ['label' => '1 CPU / 2 GB', 'cpus' => 1, 'memory_mb' => 2048, 'note' => '适合轻量应用（默认）'],
            'standard' => ['label' => '4 CPU / 8 GB', 'cpus' => 4, 'memory_mb' => 8192, 'note' => '适合长任务和多工具协作'],
            'pro' => ['label' => '8 CPU / 16 GB', 'cpus' => 8, 'memory_mb' => 16384, 'note' => '适合多 Agent 并行和持续运行'],
        ],
        'instances' => ['min' => 1, 'max' => 100, 'default' => 2],
        'concurrency_per_instance' => ['min' => 10, 'max' => 1000, 'default' => 100],
    ],
];
