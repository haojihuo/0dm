<?php

/*
 * WPS WebOffice 开放平台（solution.wps.cn）接入配置。
 *
 * 全部来自 .env：
 *   WPS_APP_ID / WPS_APP_SECRET      控制台「应用管理」里的应用 ID / 应用密钥（密钥只放服务端）
 *   WPS_ENDPOINT                      WebOffice 集群地址，默认 https://o.wpsgo.com（SDK 默认值一致）
 *   WPS_SIGNATURE_ENABLED             回调签名校验开关（排障时可关，生产必须开）
 *   WPS_SIGNATURE_SKEW_SECONDS        允许的 Date 时钟偏差，0 = 不校验时间
 *   WEBOFFICE_PUBLIC_BASE             外网能访问到本服务的基址（WPS 集群要来拉文件、推保存），
 *                                     例如 http://114.66.45.215:5174/wps（由 5174 前端 nginx 直通到本服务）
 *   WEBOFFICE_TOKEN_TTL               签给前端的文档 token 有效期（秒）
 *   WEBOFFICE_LINK_TTL                给 WPS 的下载 / 上传直链有效期（秒）
 *   WEBOFFICE_MAX_FILE_MB             单个文档大小上限
 *   WEBOFFICE_FETCH_ALLOW_HOSTS       允许服务端拉取的来源主机（逗号分隔；相对路径一律走网关）
 *   GATEWAY_URL                       本机网关（拉取 /storage/... 这类相对地址用）
 */
return [
    'app_id' => (string) env('WPS_APP_ID', ''),
    'app_secret' => (string) env('WPS_APP_SECRET', ''),
    'endpoint' => rtrim((string) env('WPS_ENDPOINT', 'https://o.wpsgo.com'), '/'),

    'signature_enabled' => filter_var(env('WPS_SIGNATURE_ENABLED', true), FILTER_VALIDATE_BOOL),
    'signature_skew' => (int) env('WPS_SIGNATURE_SKEW_SECONDS', 900),

    'public_base' => rtrim((string) env('WEBOFFICE_PUBLIC_BASE', ''), '/'),
    'token_ttl' => (int) env('WEBOFFICE_TOKEN_TTL', 7200),
    'link_ttl' => (int) env('WEBOFFICE_LINK_TTL', 1800),
    'max_file_mb' => (int) env('WEBOFFICE_MAX_FILE_MB', 50),

    'fetch_allow_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('WEBOFFICE_FETCH_ALLOW_HOSTS', ''))))),
    'gateway_url' => rtrim((string) env('GATEWAY_URL', 'http://127.0.0.1:8081'), '/'),

    'disk' => 'local',
];
