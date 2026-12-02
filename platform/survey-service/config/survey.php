<?php

/*
 * 问卷微服务配置，全部来自 .env：
 *   SURVEY_PUBLIC_BASE               手机填写页公网基址（不带尾斜杠），短链 = base/<code>
 *   SURVEY_MAX_FILE_MB               填写端附件单文件上限
 *   SURVEY_MAX_FILES_PER_QUESTION    单题最多附件数
 *   SURVEY_PUBLIC_RATE_PER_MINUTE    公开接口每 IP 每分钟请求上限
 *   COMPANY_SERVICE_URL              平台 company-service（只读：问成员等级）
 *   PLATFORM_CACHE_TTL               成员等级缓存秒数
 */
return [
    'public_base' => rtrim((string) env('SURVEY_PUBLIC_BASE', 'http://127.0.0.1:5174/s'), '/'),
    'max_file_mb' => max(1, (int) env('SURVEY_MAX_FILE_MB', 10)),
    'max_files_per_question' => max(1, (int) env('SURVEY_MAX_FILES_PER_QUESTION', 5)),
    'public_rate_per_minute' => max(1, (int) env('SURVEY_PUBLIC_RATE_PER_MINUTE', 60)),
    'company_url' => rtrim((string) env('COMPANY_SERVICE_URL', 'http://127.0.0.1:9207'), '/'),
    'platform_cache_ttl' => max(1, (int) env('PLATFORM_CACHE_TTL', 60)),
    'disk' => 'local',
    'max_questions' => 200,
    'max_options' => 100,
    'code_length' => 6,
];
