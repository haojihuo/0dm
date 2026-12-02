import { useUserStore } from '@/store/user.js'
import { hasOAuthCodeInUrl } from '@/utils/core/h5-url.js'
import {
	buildUniappPageUrl,
	normalizeQueryValue,
	syncNormalizedHashToUrl,
	mergeLaunchOptionsFromHash,
	isFieldCodeLaunchParams,
	pickFieldCodeRouteParams,
	pickEntryFormRouteParams
} from '@/utils/core/entry-url.js'

/** 登录页路径 */
export const LOGIN_PATH = '/pages/login/index'

/** 首页路径 */
export const HOME_PATH = '/pages/home/index'

/** 微信 OAuth 回调页 */
export const WECHAT_CALLBACK_PATH = '/pages/login/wechat-callback'

/** 微信绑定页 */
export const WECHAT_BIND_PATH = '/pages/login/wechat-bind'

/** 404 页路径 */
export const NOT_FOUND_PATH = '/pages/error/404'

/** 问卷填写页（扫码访客可匿名填写，不要求登录） */
export const SURVEY_FILL_PATH = '/pages/survey/fill'

/** 登录后回跳地址 storage key */
const LOGIN_REDIRECT_KEY = 'login_redirect_url'

/** 修改密码页路径 */
export const CHANGE_PASSWORD_PATH = '/pages/user/change-password'

/** URL 缺少 cid 时的提示文案 */
export const INVALID_LINK_MESSAGE = '登录失败：获取不到信息，请检查链接是否正确，确认无误后刷新重新登录。'

/**
 * H5 下将 cid 同步到地址栏 search，避免刷新后丢失
 */
export function syncCidToUrl(cid = '') {
	if (!cid) return

	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) {
		const url = new URL(window.location.href)
		url.searchParams.set('cid', String(cid))
		window.history.replaceState(window.history.state, '', url.toString())
	}
	// #endif
}

const PUBLIC_PAGE_PATHS = new Set([
	LOGIN_PATH,
	WECHAT_CALLBACK_PATH,
	WECHAT_BIND_PATH,
	NOT_FOUND_PATH,
	SURVEY_FILL_PATH
])

let guardInitialized = false

function normalizeRoutePath(url = '') {
	if (!url) return ''
	const path = String(url).split('?')[0]
	return path.startsWith('/') ? path : `/${path}`
}

function isPublicPage(path) {
	return PUBLIC_PAGE_PATHS.has(normalizeRoutePath(path))
}

/**
 * 小程序游客态：未登录时允许停留的页面（首页以未登录状态展示，不强制跳账号登录）。
 * H5 入口仍需 cid + 服务号 OAuth，保持原行为。
 */
export function isGuestAllowedPage(path) {
	const p = normalizeRoutePath(path)
	// #ifdef MP-WEIXIN
	return p === HOME_PATH
	// #endif
	// #ifndef MP-WEIXIN
	// eslint-disable-next-line no-unreachable
	return false
	// #endif
}

/**
 * 是否在微信内置浏览器（服务号 H5）
 */
export function isWeChatBrowser() {
	// #ifdef H5
	if (typeof navigator !== 'undefined') {
		return /MicroMessenger/i.test(navigator.userAgent || '')
	}
	// #endif
	return false
}

/**
 * 微信服务号内且无 token：跳过密码登录页，走 OAuth
 */
export function shouldSkipPasswordLogin() {
	const userStore = useUserStore()
	return isWeChatBrowser() && !!userStore.companyId && !userStore.token
}

/**
 * 是否需强制修改密码（初始密码）
 */
export function mustChangePassword(userInfo) {
	const info = userInfo || useUserStore().userInfo || {}
	return info.must_change_password === true || info.mustChangePassword === true
}

export function redirectToChangePassword(forced = false) {
	const currentPath = getCurrentPagePath()
	const url = forced ? `${CHANGE_PASSWORD_PATH}?forced=1` : CHANGE_PASSWORD_PATH
	if (currentPath === CHANGE_PASSWORD_PATH) return
	uni.reLaunch({ url })
}

/**
 * 从启动参数或 H5 URL 解析 cid
 */
export function parseCidFromLaunch(options = {}) {
	const query = options.query || {}

	if (query.cid) {
		return String(query.cid)
	}

	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) {
		const searchParams = new URLSearchParams(window.location.search || '')
		const cid = searchParams.get('cid')
		if (cid) return String(cid)
	}
	// #endif

	return ''
}

/**
 * 启动时从 URL 解析 cid 并写入 companyId
 * - URL 有 cid：以 URL 为准
 * - URL 无 cid 且已登录：保留 storage 中的 companyId（刷新会话）
 * - URL 无 cid 且未登录：清空 companyId（入口必须带 cid）
 */
export function resolveCompanyOnLaunch(options = {}) {
	const userStore = useUserStore()
	const urlCid = parseCidFromLaunch(options)

	if (urlCid) {
		userStore.setCompanyId(urlCid)
		return urlCid
	}

	if (userStore.token && userStore.companyId) {
		return userStore.companyId
	}

	// OAuth 回调带 code 时保留 storage 中的 companyId（双保险，redirect_uri 也会带 cid）
	if (hasOAuthCodeInUrl() && userStore.companyId) {
		return userStore.companyId
	}

	userStore.setCompanyId('')
	return ''
}

export function redirectToLogin(pendingUrl = '') {
	const redirectTarget = pendingUrl || getPendingEntryPath()

	if (shouldSkipPasswordLogin()) {
		if (redirectTarget) {
			saveLoginRedirect(redirectTarget)
		}
		const app = getApp()
		if (app && typeof app.tryStartWechatOAuth === 'function') {
			app.tryStartWechatOAuth()
		}
		return
	}

	const currentPath = getCurrentPagePath()
	if (currentPath === LOGIN_PATH) return

	if (redirectTarget) {
		saveLoginRedirect(redirectTarget)
	}

	uni.reLaunch({ url: LOGIN_PATH })
}

/** 回到首页（小程序未登录游客态：不强制跳登录） */
export function redirectToHome() {
	const currentPath = getCurrentPagePath()
	if (currentPath === HOME_PATH) return
	uni.reLaunch({ url: HOME_PATH })
}

export function redirectToNotFound() {
	const currentPath = getCurrentPagePath()
	if (currentPath === LOGIN_PATH) return
	if (currentPath === NOT_FOUND_PATH) return

	uni.reLaunch({ url: NOT_FOUND_PATH })
}

export function redirectToInvalidLink() {
	const currentPath = getCurrentPagePath()
	if (currentPath === LOGIN_PATH) return
	if (currentPath === WECHAT_CALLBACK_PATH) return
	if (currentPath === WECHAT_BIND_PATH) return
	uni.reLaunch({ url: LOGIN_PATH })
}

export function getCurrentPagePath() {
	const pages = getCurrentPages()
	if (!pages.length) return ''
	const page = pages[pages.length - 1]
	const route = page.route || page.$page?.fullPath || ''
	return normalizeRoutePath(route)
}

function buildPathFromPageOptions(route, options = {}) {
	const path = normalizeRoutePath(route)
	const params = isFieldCodeLaunchParams(options)
		? pickFieldCodeRouteParams(options)
		: pickEntryFormRouteParams(options)
	return buildUniappPageUrl(path, params)
}

/** 当前页或 H5 入口完整路径（含 query，供分享链接登录后回跳） */
export function getPendingEntryPath() {
	const pages = getCurrentPages()
	if (pages.length) {
		const page = pages[pages.length - 1]
		const route = page.route || ''
		const options = mergeLaunchOptionsFromHash(page.options || page.$page?.options || {})
		return buildPathFromPageOptions(route, options)
	}

	// #ifdef H5
	if (typeof window !== 'undefined' && window.location?.hash) {
		const hash = window.location.hash.replace(/^#/, '')
		if (hash.startsWith('/pages/')) {
			return hash
		}
	}
	// #endif

	return ''
}

export function saveLoginRedirect(url = '') {
	const normalized = String(url || '').trim()
	if (!normalized) return
	const path = normalizeRoutePath(normalized.split('?')[0])
	if (isPublicPage(path)) return
	uni.setStorageSync(LOGIN_REDIRECT_KEY, normalized.startsWith('/') ? normalized : `/${normalized}`)
}

export function clearLoginRedirect() {
	uni.removeStorageSync(LOGIN_REDIRECT_KEY)
}

/** 主动退出：清除回跳地址并进入登录页（不走微信静默 OAuth） */
export function redirectAfterLogout() {
	clearLoginRedirect()

	const currentPath = getCurrentPagePath()
	if (currentPath === LOGIN_PATH) return

	uni.reLaunch({ url: LOGIN_PATH })
}

export function resolvePostLoginUrl(fallback = '/pages/home/index') {
	const saved = uni.getStorageSync(LOGIN_REDIRECT_KEY)
	uni.removeStorageSync(LOGIN_REDIRECT_KEY)
	if (!saved) return fallback
	const path = normalizeRoutePath(String(saved).split('?')[0])
	if (isPublicPage(path)) return fallback
	return String(saved).startsWith('/') ? saved : `/${saved}`
}

/**
 * 页面访问校验：404 / 登录相关页放行；其余页面需 token
 */
export function checkPageAccess(url = '') {
	const path = normalizeRoutePath(url)

	if (isPublicPage(path)) {
		return { allowed: true, path }
	}

	const userStore = useUserStore()

	// 小程序游客态：未登录（无 token 或无企业）时允许停留首页，展示未登录状态
	if (isGuestAllowedPage(path) && (!userStore.token || !userStore.companyId)) {
		return { allowed: true, path, reason: 'guest' }
	}

	if (!userStore.companyId) {
		return { allowed: false, path, reason: 'no_company' }
	}

	if (!userStore.token) {
		return { allowed: false, path, reason: 'no_token' }
	}

	if (mustChangePassword(userStore.userInfo) && path !== CHANGE_PASSWORD_PATH) {
		return { allowed: false, path, reason: 'must_change_password' }
	}

	return { allowed: true, path }
}

function guardNavigate(args = {}) {
	const targetUrl = args.url || ''
	const result = checkPageAccess(targetUrl)

	if (result.allowed) return true

	if (result.reason === 'no_company') {
		redirectToInvalidLink()
	} else if (result.reason === 'must_change_password') {
		redirectToChangePassword(true)
	} else if (result.reason === 'no_token' && !shouldSkipPasswordLogin()) {
		redirectToLogin(targetUrl)
	}

	return false
}

function registerNavigateInterceptor() {
	const navigateApis = ['navigateTo', 'redirectTo', 'reLaunch', 'switchTab']

	navigateApis.forEach((apiName) => {
		uni.addInterceptor(apiName, {
			invoke(args) {
				return guardNavigate(args)
			},
			success() {
				syncNormalizedHashToUrl()
			}
		})
	})
}

/**
 * App.onLaunch 调用
 */
export function initRouteGuard(launchOptions = {}) {
	if (guardInitialized) return
	guardInitialized = true

	registerNavigateInterceptor()
	syncNormalizedHashToUrl()

	const companyId = resolveCompanyOnLaunch(launchOptions)
	if (companyId) {
		syncCidToUrl(companyId)
	}
	const currentPath = getCurrentPagePath()

	if (!companyId && !isPublicPage(currentPath) && !isGuestAllowedPage(currentPath)) {
		redirectToInvalidLink()
		return
	}

	if (!isPublicPage(currentPath)) {
		const result = checkPageAccess(currentPath)
		if (!result.allowed) {
			if (result.reason === 'must_change_password') {
				redirectToChangePassword(true)
			} else if (result.reason === 'no_token' && shouldSkipPasswordLogin()) {
				const pending = getPendingEntryPath()
				if (pending) {
					saveLoginRedirect(pending)
				}
			} else if (result.reason === 'no_token' && !shouldSkipPasswordLogin()) {
				redirectToLogin(getPendingEntryPath())
			}
		}
	}
}
