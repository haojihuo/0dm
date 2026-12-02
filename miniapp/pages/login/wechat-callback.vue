<template>
	<view class="callback-page" />
</template>

<script setup>
import { onLoad } from '@dcloudio/uni-app'
import { wechatOaLogin } from '@/api/auth.js'
import { useUserStore } from '@/store/user.js'
import {
	LOGIN_PATH,
	redirectToInvalidLink,
	redirectToLogin,
	syncCidToUrl,
	WECHAT_BIND_PATH,
	isWeChatBrowser,
	mustChangePassword,
	redirectToChangePassword,
	resolvePostLoginUrl
} from '@/router/guard.js'
import { hasOAuthCodeInUrl } from '@/utils/core/h5-url.js'
import { setStorage, STORAGE_KEYS } from '@/utils/core/storage.js'

const userStore = useUserStore()

function hideAuthLoading() {
	const app = getApp()
	if (app && typeof app.hideWechatAuthLoading === 'function') {
		app.hideWechatAuthLoading()
	}
}

function showAuthError(message) {
	hideAuthLoading()
	uni.showModal({
		title: '登录失败',
		content: message,
		showCancel: false
	})
}

function parseOAuthParams(options = {}) {
	let code = options.code ? String(options.code) : ''

	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) {
		const search = new URLSearchParams(window.location.search || '')
		if (!code) code = search.get('code') || ''

		const hash = window.location.hash || ''
		const qIndex = hash.indexOf('?')
		if (qIndex >= 0) {
			const hashParams = new URLSearchParams(hash.slice(qIndex + 1))
			if (!code) code = hashParams.get('code') || ''
		}
	}
	// #endif

	return { code }
}

async function handleBootWithoutCode() {
	if (userStore.token) {
		const app = getApp()
		const ok = app && typeof app.restoreSession === 'function'
			? await app.restoreSession()
			: false
		hideAuthLoading()
		if (ok) {
			syncCidToUrl(userStore.companyId)
			if (mustChangePassword()) {
				redirectToChangePassword(true)
				return
			}
			uni.reLaunch({ url: resolvePostLoginUrl() })
			return
		}
		redirectToLogin()
		return
	}

	if (isWeChatBrowser()) {
		const app = getApp()
		if (app && typeof app.tryStartWechatOAuth === 'function') {
			app.tryStartWechatOAuth()
		}
		return
	}

	hideAuthLoading()
	uni.reLaunch({ url: LOGIN_PATH })
}

onLoad(async (options) => {
	if (!userStore.companyId) {
		hideAuthLoading()
		redirectToInvalidLink()
		return
	}

	const { code } = parseOAuthParams(options || {})
	if (!code && !hasOAuthCodeInUrl()) {
		handleBootWithoutCode()
		return
	}

	if (!code) {
		showAuthError('未获取到微信授权 code')
		return
	}

	try {
		const res = await wechatOaLogin({
			company_id: userStore.companyId,
			code
		})

		if (res?.bound === false) {
			const bindTicket = res?.bind_ticket || ''
			if (!bindTicket) {
				showAuthError('未获取到绑定凭证，请重新进入')
				return
			}
			setStorage(STORAGE_KEYS.WECHAT_BIND_TICKET, bindTicket)
			hideAuthLoading()
			uni.reLaunch({ url: WECHAT_BIND_PATH })
			return
		}

		const token = res?.token || res?.access_token || ''
		if (!token) {
			showAuthError('登录失败：未获取到 token')
			return
		}

		userStore.setToken(token)

		const app = getApp()
		const ok = await app.restoreSession()
		if (!ok) {
			hideAuthLoading()
			return
		}
		syncCidToUrl(userStore.companyId)
		hideAuthLoading()
		if (mustChangePassword()) {
			redirectToChangePassword(true)
			return
		}
		uni.reLaunch({ url: resolvePostLoginUrl() })
	} catch (e) {
		showAuthError(e.message || '微信登录失败')
	}
})
</script>

<style scoped>
.callback-page {
	min-height: 100vh;
	background: #f5f7fb;
}
</style>
