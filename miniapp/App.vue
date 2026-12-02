<script>
import {
	initRouteGuard,
	redirectToLogin,
	getCurrentPagePath,
	isWeChatBrowser,
	WECHAT_CALLBACK_PATH,
	mustChangePassword,
	redirectToChangePassword,
	redirectToHome
} from '@/router/guard.js'
import { useUserStore } from '@/store/user.js'
// 移动端暂不使用 GET /api/v1/users/menu（PC 端专用），需要时再放开下面两行及 restoreSession 内对应代码
// import { useMenuStore } from '@/store/menu.js'
import { useSubscriptionStore } from '@/store/subscription.js'
import { useSystemStore } from '@/store/system.js'
import { getMe, getWechatAuthorizeUrl } from '@/api/auth.js'
// import { getUserMenu } from '@/api/user.js'
import { buildWechatOAuthRedirectUri, hasOAuthCodeInUrl } from '@/utils/core/h5-url.js'
import { prefetchUserAvatar, DEFAULT_AVATAR } from '@/utils/ui/avatar.js'
import { syncMpSession, resetMpBridgeCache } from '@/utils/mp/mp-bridge.js'
import {
	getSubscriptionBlockReason,
	isSubscriptionGrace,
	getSubscriptionBlockModal,
	getSubscriptionGraceModal,
	refreshSubscription,
	refreshAccessibleSystems
} from '@/utils/app/session-gate.js'

export default {
	onLaunch(options) {
		initRouteGuard(options || {})
		this.tryShowWechatAuthLoading()
		this.tryStartWechatOAuth()
		const userStore = useUserStore()
		if (userStore.token && userStore.companyId) {
			this.hideWechatAuthLoading()
			this.restoreSession().then((ok) => {
				if (!ok) {
					// #ifdef MP-WEIXIN
					// 小程序：会话失效/受限时回到首页未登录态，不强制跳账号登录页
					redirectToHome()
					// #endif
					// #ifndef MP-WEIXIN
					redirectToLogin()
					// #endif
					return
				}
				if (mustChangePassword()) {
					redirectToChangePassword(true)
				}
			})
		}
	},
	onShow() {
		const userStore = useUserStore()
		if (userStore.token && userStore.companyId) {
			this.refreshRuntimeGate({ showGraceModal: false }).catch(() => undefined)
		}
	},
	onHide() {
	},
	methods: {
		tryShowWechatAuthLoading() {
			const userStore = useUserStore()
			if (isWeChatBrowser() && userStore.companyId && !userStore.token) {
				this.showWechatAuthLoading()
			}
		},

		showWechatAuthLoading() {
			uni.showLoading({ title: '正在登录…', mask: true })
		},

		hideWechatAuthLoading() {
			uni.hideLoading()
		},

		tryStartWechatOAuth() {
			const userStore = useUserStore()
			if (!isWeChatBrowser() || !userStore.companyId || userStore.token) return

			const currentPath = getCurrentPagePath()
			if (hasOAuthCodeInUrl()) {
				if (currentPath !== WECHAT_CALLBACK_PATH) {
					uni.reLaunch({ url: WECHAT_CALLBACK_PATH })
				}
				return
			}

			this.startWechatOAuth()
		},

		async startWechatOAuth() {
			// #ifdef H5
			const userStore = useUserStore()
			if (!userStore.companyId || typeof window === 'undefined') return

			try {
				const redirectUri = buildWechatOAuthRedirectUri(userStore.companyId)
				const res = await getWechatAuthorizeUrl({
					company_id: userStore.companyId,
					redirect_uri: redirectUri,
					state: `oa_${Date.now()}`,
					scope: 'snsapi_base'
				})
				const url = res?.authorize_url || ''
				if (url) {
					window.location.href = url
				}
			} catch (e) {
				console.error('[wechat-oauth]', e)
			}
			// #endif
		},

		showSubscriptionModal({ title, content }) {
			return new Promise((resolve) => {
				uni.showModal({
					title: title || '提示',
					content: content || '',
					showCancel: false,
					success: () => resolve(),
					fail: () => resolve()
				})
			})
		},

		async refreshRuntimeGate(options = {}) {
			const { showGraceModal = false } = options
			const userStore = useUserStore()
			if (!userStore.token || !userStore.companyId) {
				return { ok: true }
			}

			const subscriptionStore = useSubscriptionStore()
			try {
				const subscription = await refreshSubscription()
				const blockReason = getSubscriptionBlockReason(subscription)
				if (blockReason) {
					subscriptionStore.clearSubscription()
					const modal = getSubscriptionBlockModal(subscription, blockReason)
					await this.showSubscriptionModal(modal)
					return { ok: false, reason: blockReason }
				}

				if (showGraceModal && isSubscriptionGrace(subscription)) {
					await this.showSubscriptionModal(getSubscriptionGraceModal(subscription))
				}
			} catch (e) {
				subscriptionStore.clearSubscription()
				await this.showSubscriptionModal({
					title: '提示',
					content: '无法验证企业套餐状态，请稍后重试。'
				})
				return { ok: false, reason: 'invalid' }
			}

			try {
				await refreshAccessibleSystems()
			} catch (e) {
				// 保留缓存列表，避免刷新失败导致首页空白
			}

			return { ok: true }
		},

		async restoreSession() {
			const userStore = useUserStore()
			if (!userStore.token) return false

			try {
				const meRes = await getMe()
				const userInfo = meRes.user || meRes.userInfo || meRes

				userStore.setAuthSession({
					token: userStore.token,
					userInfo,
					companyInfo: meRes.company || meRes.companyInfo || null
				})

				// 微信小程序：把 openid 绑到当前用户（订阅消息推送用）。全静默，不阻塞会话恢复
				syncMpSession().catch(() => undefined)

				const avatarTask = prefetchUserAvatar(userInfo)
					.then((url) => {
						userStore.setAvatarUrl(url)
					})
					.catch(() => {
						userStore.setAvatarUrl(DEFAULT_AVATAR)
					})

				const subscriptionStore = useSubscriptionStore()
				let subscription = null
				try {
					subscription = await refreshSubscription()
				} catch (e) {
					subscriptionStore.clearSubscription()
					await this.showSubscriptionModal({
						title: '提示',
						content: '无法验证企业套餐状态，请稍后重试。'
					})
					return false
				}

				const blockReason = getSubscriptionBlockReason(subscription)
				if (blockReason) {
					subscriptionStore.clearSubscription()
					await this.showSubscriptionModal(getSubscriptionBlockModal(subscription, blockReason))
					return false
				}

				if (isSubscriptionGrace(subscription)) {
					await this.showSubscriptionModal(getSubscriptionGraceModal(subscription))
				}

				// 移动端暂不使用 GET /api/v1/users/menu（PC 端专用），需要时再放开
				// const menuStore = useMenuStore()
				// try {
				// 	const menuData = await getUserMenu()
				// 	const menus = Array.isArray(menuData) ? menuData : (menuData?.menus || [])
				// 	menuStore.setMenus(menus)
				// } catch (e) {
				// 	menuStore.setMenus([])
				// }

				const systemStore = useSystemStore()
				try {
					await refreshAccessibleSystems()
				} catch (e) {
					systemStore.setSystems([])
				}

				await avatarTask

				return true
			} catch (e) {
				uni.showToast({
					title: '登录已过期，请重新登录',
					icon: 'none'
				})
				userStore.clearAuth()
				resetMpBridgeCache()
				// 具体跳转交给调用方（onLaunch：小程序回首页游客态 / H5 跳登录；登录页自行处理）
				return false
			}
		}
	}
}
</script>

<style>
	/* 全局字体与正文基准 */
	page {
		font-family: -apple-system, BlinkMacSystemFont, 'PingFang SC', 'Hiragino Sans GB',
			'Microsoft YaHei', 'Helvetica Neue', Helvetica, Arial, sans-serif;
		font-size: 28rpx;
		line-height: 1.5;
		color: #323233;
		-webkit-font-smoothing: antialiased;
	}

	/* H5：toast / modal 需高于业务 Bottom Sheet（常见 1200~3000） */
	uni-toast,
	uni-modal,
	.uni-toast,
	.uni-sample-toast {
		z-index: 10050 !important;
	}
</style>
