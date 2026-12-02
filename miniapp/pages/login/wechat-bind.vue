<template>
	<view class="bind-page">
		<view class="bind-header">
			<text class="bind-title">绑定平台账号</text>
			<text class="bind-desc">当前微信尚未绑定，请输入手机号和密码完成绑定</text>
		</view>

		<view class="bind-form">
			<view class="form-item">
				<text class="form-label">手机号</text>
				<input
					v-model="mobile"
					class="form-input"
					type="number"
					maxlength="11"
					placeholder="请输入手机号"
				/>
			</view>
			<view class="form-item">
				<text class="form-label">密码</text>
				<input
					v-model="password"
					class="form-input"
					:password="true"
					placeholder="请输入密码"
				/>
			</view>
		</view>

		<view class="bind-action">
			<button
				class="bind-btn"
				type="primary"
				:disabled="loading"
				@click="handleBindLogin"
			>{{ loading ? '绑定中...' : '绑定并登录' }}</button>
		</view>
	</view>
</template>

<script setup>
import { ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { wechatOaBindLogin } from '@/api/auth.js'
import { useUserStore } from '@/store/user.js'
import { INVALID_LINK_MESSAGE, redirectToInvalidLink, syncCidToUrl, mustChangePassword, redirectToChangePassword, resolvePostLoginUrl } from '@/router/guard.js'
import { getStorage, removeStorage, STORAGE_KEYS } from '@/utils/core/storage.js'

const userStore = useUserStore()

const mobile = ref('')
const password = ref('')
const loading = ref(false)
const bindTicket = ref('')

function validate() {
	if (!mobile.value || mobile.value.length !== 11) {
		uni.showToast({ title: '请输入正确的手机号', icon: 'none' })
		return false
	}
	if (!password.value) {
		uni.showToast({ title: '请输入密码', icon: 'none' })
		return false
	}
	return true
}

onLoad(() => {
	const app = getApp()
	if (app && typeof app.hideWechatAuthLoading === 'function') {
		app.hideWechatAuthLoading()
	}

	if (!userStore.companyId) {
		redirectToInvalidLink()
		return
	}

	const ticket = getStorage(STORAGE_KEYS.WECHAT_BIND_TICKET, '')
	if (!ticket) {
		uni.showToast({ title: '绑定凭证已失效，请重新进入', icon: 'none' })
		const app = getApp()
		if (app && typeof app.tryStartWechatOAuth === 'function') {
			app.tryStartWechatOAuth()
		}
		return
	}
	bindTicket.value = ticket
})

async function handleBindLogin() {
	if (!validate()) return
	if (loading.value) return
	if (!userStore.companyId) {
		uni.showToast({ title: INVALID_LINK_MESSAGE, icon: 'none' })
		return
	}
	if (!bindTicket.value) {
		uni.showToast({ title: '绑定凭证已失效，请重新进入', icon: 'none' })
		return
	}

	loading.value = true

	try {
		const res = await wechatOaBindLogin({
			company_id: userStore.companyId,
			bind_ticket: bindTicket.value,
			mobile: mobile.value,
			password: password.value
		})

		removeStorage(STORAGE_KEYS.WECHAT_BIND_TICKET)

		const token = res?.token || res?.access_token || ''
		if (!token) {
			uni.showToast({ title: '绑定失败：未获取到 token', icon: 'none' })
			return
		}

		userStore.setToken(token)

		const app = getApp()
		const ok = await app.restoreSession()
		if (!ok) return
		syncCidToUrl(userStore.companyId)
		if (mustChangePassword()) {
			redirectToChangePassword(true)
			return
		}
		uni.reLaunch({ url: resolvePostLoginUrl() })
	} catch (err) {
		const msg = err.message || '绑定失败'
		uni.showToast({ title: msg, icon: 'none' })
	} finally {
		loading.value = false
	}
}
</script>

<style scoped>
.bind-page {
	min-height: 100vh;
	background: #fff;
	padding: 0 64rpx;
	box-sizing: border-box;
}

.bind-header {
	padding-top: calc(env(safe-area-inset-top) + 120rpx);
	padding-bottom: 60rpx;
}

.bind-title {
	display: block;
	font-size: 48rpx;
	font-weight: 600;
	color: #323233;
	margin-bottom: 16rpx;
}

.bind-desc {
	display: block;
	font-size: 28rpx;
	line-height: 1.6;
	color: #969799;
}

.bind-form {
	padding-bottom: 60rpx;
}

.form-item {
	border-bottom: 1px solid #ebedf0;
	padding: 28rpx 0;
}

.form-label {
	display: block;
	font-size: 28rpx;
	color: #646566;
	margin-bottom: 16rpx;
}

.form-input {
	width: 100%;
	height: 80rpx;
	font-size: 32rpx;
	color: #323233;
}

.bind-action {
	padding-top: 20rpx;
}

.bind-btn {
	width: 100%;
	height: 96rpx;
	line-height: 96rpx;
	font-size: 32rpx;
	border-radius: 12rpx;
	background: #1989fa;
	color: #fff;
	border: none;
}
</style>
