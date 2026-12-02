<?php
/**
 * 通用协议 API 访问控制
 * 生产环境请将 token 改为强随机值，并与请求头 X-Protocol-Api-Token 保持一致
 */
return [
    'enabled'        => true,
    'require_token'  => true,
    'token'            => 'change-me-protocol-api-token',
    'default_timeout'  => 5,
    'max_payload_bytes'=> 1048576,
    'allow_private_range' => true,
];
