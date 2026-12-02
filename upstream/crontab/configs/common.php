<?php
/**
 * 系统公共配置信息
 */
return [
	'version'					=>	'0.1.0', //系统版本号
    'runenv'					=>	'dev', //prod:生产环境，dev:开发环境，test:测试环境 默认情况下为prod
    'debug'					    =>	true, //查看程序执行情况 例如运行时间、消耗内存等
    'db'						=>	include(__DIR__.DS.'db.php'), //数据库配置信息
	'URL_API' => 'https://crontab.jdyclouds.com/', // 本 API 服务对外地址
	'URL_CLOUD' => 'https://cloud.jdyclouds.com/', // 关联云平台（Vue 前端 / SSO 所在域）
	'URL_CUBE' => 'https://cube.jdyclouds.com/', // 魔方表单（字段编码器回调失败时兜底拉实例成员）
	// Crontab 文件生成（供 Timingtask::updateCrontabFiles 使用）
	'CRONTAB_ROOT' => '/alidata/www/crontab',
	'DEFAULT_SERVER_IP' => '103.236.97.31',
	// Api.getcrontablist 只读当前项目为默认服务器生成的 cron 文件
	'CRONTAB_LIST_FILE' => '/alidata/www/crontab/crontab/1032369731.cron',
	// installcrontab.sh 安装目标用户（默认 root；生产建议改为低权限专用账号并配置目录权限）
	'CRONTAB_INSTALL_USER' => 'root',
];