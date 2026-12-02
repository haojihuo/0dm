import request from '@/utils/core/request.js'

/**
 * 端标识：写入 Sanctum token name（auth:miniprogram），与 pc / h5 会话互不挤占。
 * 5174（jdy2 overlay）已放行 miniprogram：网关 AuthEngineController 三处 in:pc,h5,miniprogram +
 * users-service AuthConstants::passwordAuthClients()。现网 5173 未放行，连 5173 会 422「选中的client无效」。
 */
// #ifdef MP-WEIXIN
export const AUTH_CLIENT = 'miniprogram'
// #endif
// #ifndef MP-WEIXIN
export const AUTH_CLIENT = 'h5'
// #endif

/**
 * 校验手机号 + 密码，返回可登录企业列表（不签发 token）
 * @param {{ username: string, password: string }} data
 * @returns {Promise<{ user_id: number, companies: Array<{company_id:number, company_name:string}>, suspended_companies: Array }>}
 */
export function loginCompanies(data) {
	return request({
		url: '/api/v1/auth/companies',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/**
 * 手机号 + 密码登录
 * @param {{ username: string, password: string, company_id: string }} data
 */
export function login(data) {
	return request({
		url: '/api/v1/auth/login',
		method: 'POST',
		data: {
			...data,
			client: AUTH_CLIENT
		},
		skipAuth: true
	})
}

/**
 * 获取当前登录用户信息（含企业信息）
 */
export function getMe() {
	return request({
		url: '/api/v1/auth/me',
		method: 'GET'
	})
}

/**
 * 退出登录
 */
export function logout() {
	return request({
		url: '/api/v1/auth/logout',
		method: 'POST'
	})
}

/** 获取公众号网页授权 URL */
export function getWechatAuthorizeUrl(data) {
	return request({
		url: '/api/v1/auth/wechat/authorize-url',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/** 公众号 H5 OAuth 静默登录 */
export function wechatOaLogin(data) {
	return request({
		url: '/api/v1/auth/wechat/oa-login',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/** 公众号 H5 绑定手机号并登录 */
export function wechatOaBindLogin(data) {
	return request({
		url: '/api/v1/auth/wechat/oa-bindlogin',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/**
 * 发送短信验证码
 * @param {{ mobile: string, scene: 'register' | 'reset_password' | 'change_password' }} data
 */
export function sendSms(data) {
	return request({
		url: '/api/v1/auth/sms/send',
		method: 'POST',
		data,
		skipAuth: true
	})
}

/**
 * 修改密码（短信验证码）
 * @param {{ mobile: string, code: string, password: string }} data
 */
export function changePassword(data) {
	return request({
		url: '/api/v1/auth/change-password',
		method: 'POST',
		data
	})
}

/**
 * 修改密码（校验当前密码，首次强制改密）
 * @param {{ current_password: string, password: string }} data
 */
export function changePasswordByCurrent(data) {
	return request({
		url: '/api/v1/auth/change-password',
		method: 'POST',
		data
	})
}
