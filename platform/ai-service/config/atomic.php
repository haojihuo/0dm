<?php

/*
 * 发布器（原网关 AiImport）直连的原子服务地址。
 * 迁入 ai-service 后，网关只剩透传；落库由这里的 TenantWriter 用 X-Company-Id / X-User-Id 直接写各原子服务。
 */
return [
    'mode' => env('ATOMIC_MODE', 'remote'),

    'users_url' => rtrim(env('ATOMIC_USERS_URL', 'http://127.0.0.1:9206'), '/'),
    'company_url' => rtrim(env('ATOMIC_COMPANY_URL', 'http://127.0.0.1:9207'), '/'),
    'forms_url' => rtrim(env('ATOMIC_FORMS_URL', 'http://127.0.0.1:9202'), '/'),
    'workflow_url' => rtrim(env('ATOMIC_WORKFLOW_URL', 'http://127.0.0.1:9203'), '/'),
    'print_url' => rtrim(env('ATOMIC_PRINT_URL', 'http://127.0.0.1:9212'), '/'),
    'data_factory_url' => rtrim(env('ATOMIC_DATAFACTORY_URL', 'http://127.0.0.1:9210'), '/'),
    'data_factory_app_id' => (int) env('DF_APP_ID', 1),

    /*
     * 发布器回报进度/收尾时调用的是本服务自己的 import-runs 接口（保持原网关↔ai-service 契约不变）。
     * 默认走本机回环；内部调用带 X-Ai-Internal-Token，网关透传层不会转发这个头。
     */
    /*
     * 访问控制总开关。只在 phpunit 里关掉（老用例直接打 X-Company-Id 头，不走权限名单）。
     */
    'acl_enabled' => filter_var(env('AI_ACL_ENABLED', true), FILTER_VALIDATE_BOOL),

    'self_url' => rtrim(env('AI_SELF_URL', 'http://127.0.0.1:'.env('SERVICE_PORT', '9213')), '/'),
    'internal_token' => (string) env('AI_INTERNAL_TOKEN', ''),
    // 与 users/company-service 共享（上游 9a87983b 起 GET /companies/{id} 要 Bearer；取企业名改走 internal/companies/{id}/summary）
    'internal_service_token' => (string) env('INTERNAL_SERVICE_TOKEN', ''),

    /*
     * 演示数据：只走 forms / workflow 的公开接口，靠本服务的账本表 ai_demo_instances
     * 区分演示与真实数据（见 Publish\DemoData\DemoDataSeeder）。默认关闭，5174 打开。
     */
    'demo_data_enabled' => filter_var(env('AI_DEMO_DATA_ENABLED', false), FILTER_VALIDATE_BOOL),

    /*
     * 报告 Word 页脚二维码指向的手机端查看页，`{id}` 换成报告 id。
     * 例：http://114.66.45.215:5174/report-view?id={id}。留空则页脚不印二维码。
     */
    'report_view_url' => (string) env('AI_REPORT_VIEW_URL', ''),
];
