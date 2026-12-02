<template>
	<view class="login-page">
		<image
			class="login-bg login-bg--mobile"
			src="/static/images/login_bg2.jpg"
			mode="aspectFill"
		/>
		<image
			class="login-bg login-bg--desktop"
			src="/static/images/login_bg1.jpg"
			mode="aspectFill"
		/>
		<view class="login-overlay" />

		<view class="login-panel">
			<view class="login-brand">
				<text class="login-title">{{ step === 'company' ? '选择企业' : '账号登录' }}</text>
				<text class="login-subtitle">{{ step === 'company' ? '该账号属于多家企业，请选择要进入的企业' : '欢迎使用企业办公平台' }}</text>
			</view>

			<view v-if="step === 'company'" class="company-list">
				<view
					v-for="item in companyOptions"
					:key="item.company_id"
					class="company-item"
					:class="{ 'company-item--active': String(item.company_id) === String(selectedCompanyId) }"
					@click="selectedCompanyId = String(item.company_id)"
				>
					<text class="company-item-name">{{ item.company_name || ('企业 ' + item.company_id) }}</text>
					<text v-if="String(item.company_id) === String(selectedCompanyId)" class="company-item-check">✓</text>
				</view>
				<view class="company-back" @click="backToAccount">
					<text class="company-back-text">返回重新输入账号</text>
				</view>
			</view>

			<view v-else class="login-form">
				<view class="form-row">
					<image
						class="form-row-icon"
						src="/static/images/settings-phone.svg"
						mode="aspectFit"
					/>
					<input
						v-model="mobile"
						class="form-row-input"
						type="number"
						maxlength="11"
						placeholder="请输入手机号"
						placeholder-class="form-placeholder"
					/>
				</view>

				<view class="form-row">
					<image
						class="form-row-icon"
						src="/static/images/login-lock.svg"
						mode="aspectFit"
					/>
					<input
						v-model="password"
						class="form-row-input"
						:password="!showPassword"
						placeholder="请输入密码"
						placeholder-class="form-placeholder"
						confirm-type="go"
						@confirm="handleLogin"
						@keyup.enter="handleLogin"
					/>
					<view class="form-eye" @click="togglePassword">
						<image
							class="form-eye-icon"
							src="/static/images/login-eye.svg"
							mode="aspectFit"
						/>
					</view>
				</view>

				<view class="remember-row" @click="toggleRemember">
					<view class="remember-check" :class="{ 'remember-check--active': rememberAccount }">
						<text v-if="rememberAccount" class="remember-check-mark">✓</text>
					</view>
					<text class="remember-text">记住账号</text>
				</view>
			</view>

			<button
				class="login-btn"
				type="primary"
				:disabled="loading || (step === 'company' && !selectedCompanyId)"
				@click="handleLogin"
			>{{ loading ? '登录中...' : (step === 'company' ? '进入企业' : '登 录') }}</button>
		</view>
	</view>
</template>

<script setup>
import { ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import { login, loginCompanies } from '@/api/auth.js'
import { useUserStore } from '@/store/user.js'
import { INVALID_LINK_MESSAGE, syncCidToUrl, mustChangePassword, redirectToChangePassword, resolvePostLoginUrl } from '@/router/guard.js'
import {
	getStorageJSON,
	setStorageJSON,
	removeStorage,
	STORAGE_KEYS
} from '@/utils/core/storage.js'

const userStore = useUserStore()

const mobile = ref('')
const password = ref('')
const loading = ref(false)
const showPassword = ref(false)
const rememberAccount = ref(false)

/** 'account' 输入账号密码；'company' 账号属于多家企业时选择企业 */
const step = ref('account')
const companyOptions = ref([])
const selectedCompanyId = ref('')

/** 上次成功进入的企业，小程序没有 URL cid 时作为默认选项 */
const LAST_COMPANY_KEY = 'last_company_id'

onLoad(() => {
	const saved = getStorageJSON(STORAGE_KEYS.LOGIN_REMEMBER, null)
	if (saved?.remember && saved?.mobile) {
		rememberAccount.value = true
		mobile.value = String(saved.mobile)
	}
})

function togglePassword() {
	showPassword.value = !showPassword.value
}

function toggleRemember() {
	rememberAccount.value = !rememberAccount.value
	if (!rememberAccount.value) {
		removeStorage(STORAGE_KEYS.LOGIN_REMEMBER)
	}
}

function persistRememberAccount() {
	if (rememberAccount.value && mobile.value) {
		setStorageJSON(STORAGE_KEYS.LOGIN_REMEMBER, {
			remember: true,
			mobile: mobile.value
		})
		return
	}
	removeStorage(STORAGE_KEYS.LOGIN_REMEMBER)
}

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

function backToAccount() {
	step.value = 'account'
	companyOptions.value = []
	selectedCompanyId.value = ''
}

/**
 * 解析本次登录要进入的企业 ID。
 * - H5：入口 URL 必带 cid，缺失即视为链接无效（保持原行为）
 * - 小程序：没有 URL，先用账密换企业列表；一家直接进，多家进入选择步骤
 * @returns {Promise<string>} 空串表示本轮不登录（已切到选择步骤或已提示）
 */
async function resolveCompanyId() {
	if (step.value === 'company') {
		return selectedCompanyId.value
	}
	if (userStore.companyId) {
		return userStore.companyId
	}

	// #ifndef MP-WEIXIN
	uni.showToast({ title: INVALID_LINK_MESSAGE, icon: 'none' })
	return ''
	// #endif

	// #ifdef MP-WEIXIN
	const res = await loginCompanies({
		username: mobile.value,
		password: password.value
	})
	const companies = Array.isArray(res?.companies) ? res.companies : []
	const suspended = Array.isArray(res?.suspended_companies) ? res.suspended_companies : []

	if (!companies.length) {
		uni.showToast({
			title: suspended.length ? '所属企业已停用，请联系管理员' : '该账号未加入任何企业',
			icon: 'none'
		})
		return ''
	}
	if (companies.length === 1) {
		return String(companies[0].company_id)
	}

	const last = String(uni.getStorageSync(LAST_COMPANY_KEY) || '')
	companyOptions.value = companies
	selectedCompanyId.value = companies.some((c) => String(c.company_id) === last)
		? last
		: String(companies[0].company_id)
	step.value = 'company'
	return ''
	// #endif
}

async function handleLogin() {
	if (!validate()) return
	if (loading.value) return

	loading.value = true

	try {
		const companyId = await resolveCompanyId()
		if (!companyId) return

		const loginRes = await login({
			username: mobile.value,
			password: password.value,
			company_id: companyId
		})
		userStore.setCompanyId(companyId)
		uni.setStorageSync(LAST_COMPANY_KEY, companyId)

		const token = loginRes.token || loginRes.access_token || ''
		if (!token) {
			uni.showToast({ title: INVALID_LINK_MESSAGE, icon: 'none' })
			return
		}

		userStore.setToken(token)
		persistRememberAccount()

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
		const msg = err.message || '登录失败'
		uni.showToast({ title: msg, icon: 'none' })
	} finally {
		loading.value = false
	}
}
</script>

<style scoped>
.login-page {
	position: relative;
	min-height: 100vh;
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 48rpx 40rpx calc(48rpx + env(safe-area-inset-bottom));
	box-sizing: border-box;
	overflow: hidden;
}

.login-bg {
	position: absolute;
	top: 0;
	left: 0;
	width: 100%;
	height: 100%;
	z-index: 0;
}

.login-bg--desktop {
	display: none;
}

.login-bg--mobile {
	display: block;
}

.login-overlay {
	position: absolute;
	top: 0;
	left: 0;
	width: 100%;
	height: 100%;
	z-index: 1;
	background: linear-gradient(
		180deg,
		rgba(255, 255, 255, 0.08) 0%,
		rgba(255, 255, 255, 0.55) 42%,
		rgba(255, 255, 255, 0.72) 100%
	);
}

.login-panel {
	position: relative;
	z-index: 2;
	width: 100%;
	max-width: 640rpx;
	padding: 56rpx 40rpx 48rpx;
	background: rgba(255, 255, 255, 0.94);
	border-radius: 24rpx;
	box-shadow: 0 16rpx 48rpx rgba(25, 137, 250, 0.12);
	box-sizing: border-box;
}

.login-brand {
	margin-bottom: 48rpx;
}

.login-title {
	display: block;
	font-size: 48rpx;
	font-weight: 600;
	color: #323233;
	line-height: 1.3;
	margin-bottom: 12rpx;
}

.login-subtitle {
	display: block;
	font-size: 26rpx;
	color: #969799;
	line-height: 1.4;
}

.login-form {
	margin-bottom: 40rpx;
}

.form-row {
	display: flex;
	align-items: center;
	height: 96rpx;
	padding: 0 28rpx;
	margin-bottom: 24rpx;
	background: #fff;
	border: 1px solid #dcdee0;
	border-radius: 48rpx;
	box-sizing: border-box;
	transition: border-color 0.2s;
}

.form-row:focus-within {
	border-color: #1989fa;
	box-shadow: 0 0 0 2rpx rgba(25, 137, 250, 0.12);
}

/* 多企业选择步骤 */
.company-list {
	margin-bottom: 16rpx;
	max-height: 50vh;
	overflow-y: auto;
}

.company-item {
	display: flex;
	align-items: center;
	justify-content: space-between;
	min-height: 96rpx;
	padding: 20rpx 28rpx;
	margin-bottom: 20rpx;
	background: #fff;
	border: 1px solid #dcdee0;
	border-radius: 24rpx;
	box-sizing: border-box;
}

.company-item--active {
	border-color: #1989fa;
	background: #f0f7ff;
}

.company-item-name {
	flex: 1;
	font-size: 30rpx;
	color: #323233;
	line-height: 1.4;
}

.company-item-check {
	margin-left: 16rpx;
	font-size: 32rpx;
	color: #1989fa;
	font-weight: 600;
}

.company-back {
	padding: 8rpx 0 4rpx;
	text-align: center;
}

.company-back-text {
	font-size: 26rpx;
	color: #969799;
}

.form-row-icon {
	width: 36rpx;
	height: 36rpx;
	flex-shrink: 0;
	margin-right: 20rpx;
	opacity: 0.85;
}

.form-row-input {
	flex: 1;
	min-width: 0;
	height: 96rpx;
	font-size: 30rpx;
	color: #323233;
	line-height: 96rpx;
	background: transparent;
}

.form-eye {
	flex-shrink: 0;
	width: 56rpx;
	height: 56rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	margin-left: 8rpx;
}

.form-eye-icon {
	width: 36rpx;
	height: 36rpx;
	display: block;
	opacity: 0.5;
}

.form-placeholder {
	color: #c8c9cc;
	font-size: 30rpx;
}

.remember-row {
	display: flex;
	align-items: center;
	margin-top: 8rpx;
	padding-left: 8rpx;
}

.remember-check {
	width: 32rpx;
	height: 32rpx;
	border: 1px solid #dcdee0;
	border-radius: 6rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	box-sizing: border-box;
	background: #fff;
}

.remember-check--active {
	background: #1989fa;
	border-color: #1989fa;
}

.remember-check-mark {
	font-size: 22rpx;
	color: #fff;
	line-height: 1;
}

.remember-text {
	margin-left: 12rpx;
	font-size: 26rpx;
	color: #646566;
	line-height: 1.4;
}

.login-btn {
	width: 100%;
	height: 96rpx;
	line-height: 96rpx;
	font-size: 32rpx;
	font-weight: 500;
	border-radius: 48rpx;
	background: linear-gradient(135deg, #1989fa 0%, #0066cc 100%);
	color: #fff;
	border: none;
	box-shadow: 0 12rpx 28rpx rgba(25, 137, 250, 0.32);
}

.login-btn::after {
	border: none;
}

.login-btn[disabled] {
	opacity: 0.65;
	box-shadow: none;
}

@media screen and (min-width: 768px) {
	.login-page {
		padding: 40px 24px;
	}

	.login-bg--desktop {
		display: block;
	}

	.login-bg--mobile {
		display: none;
	}

	.login-overlay {
		background: rgba(255, 255, 255, 0.15);
	}

	.login-panel {
		width: 420px;
		max-width: 92vw;
		padding: 48px 40px 40px;
		border-radius: 16px;
		box-shadow: 0 20px 60px rgba(15, 76, 129, 0.18);
	}

	.login-brand {
		margin-bottom: 36px;
		text-align: center;
	}

	.login-title {
		font-size: 28px;
		margin-bottom: 8px;
	}

	.login-subtitle {
		font-size: 14px;
	}

	.login-form {
		margin-bottom: 28px;
	}

	.form-row {
		height: 48px;
		padding: 0 16px;
		margin-bottom: 16px;
		border-radius: 24px;
	}

	.form-row:focus-within {
		box-shadow: 0 0 0 2px rgba(25, 137, 250, 0.12);
	}

	.form-row-icon {
		width: 18px;
		height: 18px;
		margin-right: 12px;
	}

	.form-row-input {
		height: 48px;
		font-size: 15px;
		line-height: 48px;
	}

	.form-eye {
		width: 32px;
		height: 32px;
	}

	.form-eye-icon {
		width: 18px;
		height: 18px;
	}

	.form-placeholder {
		font-size: 15px;
	}

	.remember-check {
		width: 16px;
		height: 16px;
		border-radius: 3px;
	}

	.remember-check-mark {
		font-size: 12px;
	}

	.remember-text {
		font-size: 13px;
	}

	.login-btn {
		height: 48px;
		line-height: 48px;
		font-size: 16px;
		border-radius: 24px;
	}
}
</style>
