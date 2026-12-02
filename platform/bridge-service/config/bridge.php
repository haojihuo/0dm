<?php

/*
 * 普惠智巡 × 津点云 身份桥（津点云侧）配置。全部来自 .env，见 .env.example。
 * 两把密钥不同：inbound 验普惠智巡签的 assertion / webhook；outbound 签给普惠智巡的 assertion / 调它的 /api/bridge/v1。
 */
return [
    'self_code' => env('BRIDGE_SELF_CODE', 'jdy2'),
    'peer_code' => env('BRIDGE_PEER_CODE', 'yinhuan-bridge'),
    // 《对接契约 v1》版本号：assertion / 事件信封 / ping 都带
    'contract' => (string) env('BRIDGE_CONTRACT', '1.0'),
    'peer_base' => rtrim((string) env('BRIDGE_PEER_BASE', 'https://snap1.diandianjfb.cn/api'), '/'),
    'peer_landing' => (string) env('BRIDGE_PEER_LANDING', 'https://snap1.diandianjfb.cn/partner/sso/landing'),

    'inbound_secret' => (string) env('BRIDGE_INBOUND_SECRET', ''),
    'outbound_secret' => (string) env('BRIDGE_OUTBOUND_SECRET', ''),
    // 本服务自己的内部口令：/admin/* 与 users-service overlay 的 issue-token 都用它
    'internal_token' => (string) env('BRIDGE_INTERNAL_TOKEN', ''),

    'auto_provision' => filter_var(env('BRIDGE_AUTO_PROVISION', true), FILTER_VALIDATE_BOOL),
    'allow_super_admin' => filter_var(env('BRIDGE_ALLOW_SUPER_ADMIN', false), FILTER_VALIDATE_BOOL),
    // 出站登录时把普惠智巡 tenant 当作 company_id 数字自动落 bridge_tenant（方案 §5.5 A.2；测试期兜底）。
    // 契约 v1.1 起 tenant = 机构编号 partner_no（非数字），正式绑定走 §4b match / bind / provision。
    'auto_link_tenant' => filter_var(env('BRIDGE_AUTO_LINK_TENANT', true), FILTER_VALIDATE_BOOL),
    // §4b provision 新建企业用的套餐 id（空 / 0 = 上游默认试用套餐；5174 无限测试套餐是 100）与企业编码前缀
    'provision_plan_id' => (int) env('BRIDGE_PROVISION_PLAN_ID', 0),
    'provision_code_prefix' => (string) env('BRIDGE_PROVISION_CODE_PREFIX', 'YH-'),
    // TENANT_PROFILE 事件把机构名同步到企业名
    'sync_company_name' => filter_var(env('BRIDGE_SYNC_COMPANY_NAME', true), FILTER_VALIDATE_BOOL),
    // 契约 v1.2 §4.5 TENANT_PLAN：status=NONE（机构没有任何套餐）是否也锁定租户。契约写「ACTIVE 以外一律锁定」，默认 true；
    // 联调期想让没买套餐的机构仍可用津点云自己的套餐档兜底，改 false（EXPIRED / lowcodeEnabled=false 始终锁定）
    'plan_lock_on_none' => filter_var(env('BRIDGE_PLAN_LOCK_NONE', true), FILTER_VALIDATE_BOOL),
    // 锁定的租户 SSO 不让进（契约：lowcodeEnabled=false 等同锁定，成员保留但不能进入）；false = 只由网关做只读，不拦登录
    'plan_lock_blocks_sso' => filter_var(env('BRIDGE_PLAN_LOCK_BLOCKS_SSO', true), FILTER_VALIDATE_BOOL),

    // 公网前缀：nginx proxy_pass 去掉了 /bridge-api，但 HMAC canonical 与 302 Location 都要用公网路径
    'public_prefix' => '/'.trim((string) env('BRIDGE_PUBLIC_PREFIX', '/bridge-api'), '/'),
    'public_base' => rtrim((string) env('BRIDGE_PUBLIC_BASE', 'http://114.66.45.215:5174'), '/'),
    'vueweb_home' => (string) env('VUEWEB_HOME', '/'),
    // SSO 进来的账号若仍是「初始密码」状态（上游自动建号 must_change_password=1），签 Token 时把密码换成随机值并清掉标志，
    // 避免 vueweb 强制跳「修改密码」页；要密码登录走「找回密码」短信重置
    'reset_initial_password' => filter_var(env('BRIDGE_RESET_INITIAL_PASSWORD', true), FILTER_VALIDATE_BOOL),
    // 允许把 /sso/landing 嵌进 iframe 的站点（CSP frame-ancestors），空格分隔。
    // 契约 §1.2：机构控台会把落地页及其后续页面放进主内容区 iframe，要放行 https://snap1.diandianjfb.cn 与 https://snap.jdyclouds.com；
    // 默认 = 这两个 + 普惠智巡落地页的 origin（去重）。
    'frame_ancestors' => (string) env('BRIDGE_FRAME_ANCESTORS', (static function (): string {
        $list = ['https://snap1.diandianjfb.cn', 'https://snap.jdyclouds.com'];
        $p = parse_url((string) env('BRIDGE_PEER_LANDING', 'https://snap1.diandianjfb.cn/partner/sso/landing'));
        if (isset($p['host'])) {
            $list[] = ($p['scheme'] ?? 'https').'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
        }

        return implode(' ', array_values(array_unique($list)));
    })()),
    // vueweb 本地存储前缀（vueweb/.env VITE_STORAGE_PREFIX）
    'storage_prefix' => (string) env('BRIDGE_VUEWEB_STORAGE_PREFIX', 'SOY_'),

    'users_url' => rtrim((string) env('USERS_SERVICE_URL', 'http://127.0.0.1:9206'), '/'),
    'company_url' => rtrim((string) env('COMPANY_SERVICE_URL', 'http://127.0.0.1:9207'), '/'),
    'gateway_url' => rtrim((string) env('GATEWAY_URL', 'http://127.0.0.1:8081'), '/'),
    'http_timeout' => (int) env('BRIDGE_HTTP_TIMEOUT', 15),

    // assertion（HS256 JWT）
    'assertion' => [
        'ttl' => (int) env('BRIDGE_ASSERTION_TTL', 60),          // 自己签出去的有效期（秒）
        'max_lifetime' => (int) env('BRIDGE_ASSERTION_MAX_LIFETIME', 300), // 收到的 exp - iat 上限
        'leeway' => (int) env('BRIDGE_CLOCK_SKEW', 30),           // 允许的时钟偏差（秒）
    ],

    // 一次性兑换票（落地页）
    'ticket_ttl' => (int) env('BRIDGE_TICKET_TTL', 60),

    // HMAC-SHA256 请求签名（普惠智巡 → /bridge/v1/*）。头名 / canonical 串做成可配，以便按《对接契约v1》对齐。
    'hmac' => [
        'header_system' => env('BRIDGE_HMAC_HEADER_SYSTEM', 'X-Bridge-System'),
        'header_timestamp' => env('BRIDGE_HMAC_HEADER_TIMESTAMP', 'X-Bridge-Timestamp'),
        'header_nonce' => env('BRIDGE_HMAC_HEADER_NONCE', 'X-Bridge-Nonce'),
        'header_signature' => env('BRIDGE_HMAC_HEADER_SIGNATURE', 'X-Bridge-Signature'),
        'signature_prefix' => env('BRIDGE_HMAC_SIGNATURE_PREFIX', 'sha256='),
        // 占位符：{method} {path} {query} {target}(= path 或 path?query) {timestamp} {nonce} {body} {body_sha256}；\n 写成字面量 \n
        // 契约 §2.2：canonical = ts \n METHOD \n target \n sha256hex(body)，target 含查询串
        'canonical' => env('BRIDGE_HMAC_CANONICAL', '{timestamp}\n{method}\n{target}\n{body_sha256}'),
        'skew' => (int) env('BRIDGE_HMAC_SKEW', 300),
        // 时间戳单位：s | ms
        'timestamp_unit' => env('BRIDGE_HMAC_TIMESTAMP_UNIT', 's'),
    ],

    // 默认 roleMap（Atlas 绑定里没下发时用）；值为津点云身份 super_admin | admin | employee（member 视为 employee）
    'role_map' => [
        'OWNER' => env('BRIDGE_ROLE_OWNER', 'admin'),
        'ADMIN' => env('BRIDGE_ROLE_ADMIN', 'admin'),
        'MEMBER' => env('BRIDGE_ROLE_MEMBER', 'employee'),
    ],

    // 对账时把映射里有、本次报文里没有的成员移出企业（只对 RECONCILE / full=true 生效）
    'reconcile_prune' => filter_var(env('BRIDGE_RECONCILE_PRUNE', true), FILTER_VALIDATE_BOOL),
    // 成员离开时：remove = 移出企业（方案 §3.3）；freeze = 只冻结
    'leave_action' => env('BRIDGE_LEAVE_ACTION', 'remove'),
    // 普惠智巡机构只有一个顶层部门时，把它合并到津点云企业根部门（机构 = 企业，不多套一层）
    'dept_merge_root' => filter_var(env('BRIDGE_DEPT_MERGE_ROOT', true), FILTER_VALIDATE_BOOL),

    // 数据保留
    'event_keep_days' => (int) env('BRIDGE_EVENT_KEEP_DAYS', 90),
];
