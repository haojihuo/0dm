<?php
/**
 * 站内信 MQTT 配置（复制为 settings.php，勿提交真实口令）。
 *
 * 安全约定：
 * - publisher_* 仅服务端 publish.php / CLI 使用，禁止打进前端
 * - 前端登录后调 Api.mymqtttoken 领取短期凭证，只能订阅本人主题
 * - Broker 须按 JWT/HTTP 鉴权校验主题，不能再用「全站一个口令」
 */
return [
	// 服务端连 Broker（TCP）
	'server' => '127.0.0.1',
	'port' => 1883,

	// 浏览器 WebSocket（经 Nginx /mqtt 反代）
	'ws_url' => 'wss://crontab.jdyclouds.com/mqtt',

	// 只写发布账号（服务端专用）
	'publisher_username' => 'mqtt_publisher',
	'publisher_password' => 'change_me_publisher_password',
	// 兼容旧字段（若未配 publisher_* 则回退）
	'username' => 'mqtt_publisher',
	'password' => 'change_me_publisher_password',

	// 订阅 JWT HMAC 密钥（须足够长且与 Broker go-auth/jwt 一致）
	'jwt_secret' => 'change_me_subscribe_jwt_secret_use_long_random',
	// 订阅凭证默认有效期（秒）
	'jwt_ttl' => 3600,

	// Broker 调 Api.mqttauthcheck 时的共享密钥（请求头 X-Mqtt-Auth-Key）
	'broker_auth_key' => 'change_me_broker_http_auth_key',

	'topic_prefix' => 'admin/push',

	// 发布账号是否允许订阅（默认否）
	'publisher_can_subscribe' => false,

	/**
	 * 鉴权后端：
	 * - dynsec：Mosquitto 2 动态安全（推荐，本机已带插件）；签发时写入只读客户端
	 * - jwt：需 Broker 装 go-auth 等 JWT 插件；password 直接为 JWT
	 */
	'auth_backend' => 'dynsec',

	// dynsec 管理员（仅本机 mosquitto_ctrl / ensure 脚本使用，勿下发前端）
	'dynsec_admin_user' => 'crontab_dynsec_admin',
	'dynsec_admin_password' => 'change_me_dynsec_admin_password',
];
