const DEFAULT_CONFIG = {
	API_BASE_URL: 'https://mp.jdyclouds.com',
	CLOUD_API_URL: 'https://mp.jdyclouds.com',
	QRCODE_API_BASE_URL: 'https://qrcode.jdyclouds.com',
	CRONTAB_API_BASE_URL: 'https://crontab.jdyclouds.com/web',
	/** PC 管理端站点，用于消息 actionUrl 相对路径补全 */
	CLOUD_WEB_BASE_URL: 'https://cloud.jdyclouds.com'
}

// #ifdef MP-WEIXIN
/**
 * 小程序没有 index.html / window.__APP_CONFIG__ 可注入，接口地址在构建时定下来：
 *   - 命令行构建（cli/）：环境变量 MP_API_ORIGIN 经 cli/vite.config.js 变成 __MP_API_ORIGIN__，正式环境用这个；
 *   - 没设、或者用 HBuilderX 构建（没有这个变量）：用下面的默认地址，指向 5174 测试环境。
 * 消息中心（crontab）挂在同域 /crontab/，二维码服务（qrstudio）挂在同域 /qr/。
 */
const MP_API_ORIGIN =
	(typeof __MP_API_ORIGIN__ !== 'undefined' && __MP_API_ORIGIN__) || 'https://jdy-cloud.jdyclouds.com'
Object.assign(DEFAULT_CONFIG, {
	API_BASE_URL: MP_API_ORIGIN,
	CLOUD_API_URL: MP_API_ORIGIN,
	CLOUD_WEB_BASE_URL: MP_API_ORIGIN,
	CRONTAB_API_BASE_URL: `${MP_API_ORIGIN}/crontab/web`,
	QRCODE_API_BASE_URL: `${MP_API_ORIGIN}/qr`
})
// #endif

function getRuntimeConfig() {
	if (typeof window !== 'undefined' && window.__APP_CONFIG__) {
		return window.__APP_CONFIG__
	}
	return {}
}

export function getConfig(key) {
	const runtime = getRuntimeConfig()
	const runtimeValue = runtime[key]
	if (runtimeValue !== undefined && runtimeValue !== null && runtimeValue !== '') {
		return runtimeValue
	}
	return DEFAULT_CONFIG[key] || ''
}

export function getApiBaseUrl() {
	return getConfig('API_BASE_URL')
}

export function getCloudApiUrl() {
	return getConfig('CLOUD_API_URL')
}

export function getQrcodeApiBaseUrl() {
	return getConfig('QRCODE_API_BASE_URL')
}

export function getCrontabApiBaseUrl() {
	return getConfig('CRONTAB_API_BASE_URL')
}

export function getCloudWebBaseUrl() {
	return getConfig('CLOUD_WEB_BASE_URL')
}
