<template>
	<view class="mine" :class="{ 'mine--large': largeFontMode }">
		<view class="mine-hero" :style="{ paddingTop: statusBarHeight + 'px' }">
			<view class="mine-hero-glow mine-hero-glow--a" />
			<view class="mine-hero-glow mine-hero-glow--b" />
			<view class="mine-bar" :style="{ height: navBarHeight + 'px' }">
				<text class="mine-bar-title">我的</text>
			</view>

			<!-- 头像与身份（参考图6/图7） -->
			<view class="profile" @click="go('/pages/user/settings')">
				<view class="profile-avatar">
					<app-image class="profile-avatar-img" :src="avatarUrl" mode="aspectFill" :preview="false" />
					<view class="profile-avatar-edit">
						<app-icon name="edit" :size="22" color="#2b6eff" />
					</view>
				</view>
				<view class="profile-body">
					<view class="profile-name-row">
						<text class="profile-name">{{ displayName }}</text>
						<view v-if="identity" class="profile-level">
							<text class="profile-level-text">{{ identity }}</text>
						</view>
					</view>
					<text class="profile-sub">{{ companyName || '未绑定企业' }} · 账号 {{ loginAccount }}</text>
					<text class="profile-link">查看或编辑个人资料 {{ '>' }}</text>
				</view>
			</view>

			<!-- 点数卡（参考图6「当前柠檬余额」渐变卡） -->
			<view class="points-card" @click="go('/pages/ai/points')">
				<view class="points-left">
					<text class="points-title">当前 AI 点数余额</text>
					<view class="points-num-row">
						<text class="points-num">{{ points.unlimited ? '不限' : formatPoints(points.balance) }}</text>
						<text v-if="!points.unlimited" class="points-unit">点</text>
					</view>
					<text class="points-meta">本月已用 {{ formatPoints(points.monthlyUsed) }}{{ points.unlimited ? ' 点 · 套餐不限额' : ` / ${formatPoints(points.monthlyLimit)} · ${points.resetsAt} 重置` }}</text>
				</view>
				<view class="points-btn">
					<text class="points-btn-text">充值</text>
				</view>
			</view>

			<!-- 资料完成度横幅（参考图6） -->
			<view class="progress-card">
				<view class="progress-text">
					<text class="progress-title">企业数字化完成度 {{ completePercent }}%</text>
					<text class="progress-desc">已托管 {{ publishedCount }} 套 AI 系统，再搭 1 套解锁「智能预警」</text>
					<view class="progress-btn" @click="go('/pages/ai/build')">
						<text class="progress-btn-text">立即搭建</text>
					</view>
				</view>
				<view class="progress-art">
					<view class="progress-art-blob progress-art-blob--1" />
					<view class="progress-art-blob progress-art-blob--2" />
					<view class="progress-art-blob progress-art-blob--3" />
				</view>
			</view>
		</view>

		<!-- 常用 -->
		<view class="group">
			<text class="group-title">常用</text>
			<view class="icon-grid">
				<view class="icon-item" @click="go('/pages/ai/points')">
					<view class="icon-box icon-box--gold"><app-icon name="gem" :size="40" color="#fff" /></view>
					<text class="icon-label">AI 点数</text>
				</view>
				<view class="icon-item" @click="go('/pages/ai/reports')">
					<view class="icon-box icon-box--purple"><app-icon name="file-text" :size="40" color="#fff" /></view>
					<text class="icon-label">我的报告</text>
				</view>
				<view class="icon-item" @click="go('/pages/survey/index')">
					<view class="icon-box icon-box--green"><app-icon name="clipboard-edit" :size="40" color="#fff" /></view>
					<text class="icon-label">我的问卷</text>
				</view>
				<view class="icon-item" @click="goApproval">
					<view class="icon-box icon-box--blue"><app-icon name="check-square" :size="40" color="#fff" /></view>
					<text class="icon-label">我的审批</text>
				</view>
			</view>
		</view>

		<!-- 偏好设置 -->
		<view class="group">
			<text class="group-title">显示与偏好</text>
			<view class="cell cell--switch">
				<view class="cell-icon cell-icon--indigo"><app-icon name="text-size" :size="30" color="#4338ca" /></view>
				<view class="cell-body">
					<text class="cell-title">简易大字版</text>
					<text class="cell-desc">放大字号与按钮，底部切换为 4 栏导航</text>
				</view>
				<switch :checked="largeFontMode" color="#2b6eff" @change="onLargeFontChange" />
			</view>
			<view class="cell cell--switch">
				<view class="cell-icon cell-icon--cyan"><app-icon name="bell" :size="30" color="#0e7490" /></view>
				<view class="cell-body">
					<text class="cell-title">审批与公告提醒</text>
					<text class="cell-desc">通过小程序订阅消息推送</text>
				</view>
				<switch :checked="notifyEnabled" color="#2b6eff" @change="onNotifyChange" />
			</view>
		</view>

		<!-- 其它 -->
		<view class="group">
			<text class="group-title">其它</text>
			<view class="cell" @click="go('/pages/user/company')">
				<view class="cell-icon cell-icon--blue"><app-icon name="building" :size="30" color="#1d4ed8" /></view>
				<view class="cell-body">
					<text class="cell-title">企业信息</text>
					<text v-if="companyName" class="cell-desc">{{ companyName }}</text>
				</view>
				<text class="cell-arrow">{{ '>' }}</text>
			</view>
			<view class="cell" @click="go('/pages/user/permissions')">
				<view class="cell-icon cell-icon--amber"><app-icon name="badge-check" :size="30" color="#b45309" /></view>
				<view class="cell-body">
					<text class="cell-title">我的权限</text>
					<text class="cell-desc">{{ identity || '普通成员' }} · {{ systemCount }} 个可访问系统</text>
				</view>
				<text class="cell-arrow">{{ '>' }}</text>
			</view>
			<view class="cell" @click="go('/pages/user/settings')">
				<view class="cell-icon cell-icon--gray"><app-icon name="settings" :size="30" color="#475569" /></view>
				<view class="cell-body">
					<text class="cell-title">账号与设置</text>
					<text class="cell-desc">头像、个人信息、修改密码、切换账号</text>
				</view>
				<text class="cell-arrow">{{ '>' }}</text>
			</view>
			<view class="cell" @click="showFeedback">
				<view class="cell-icon cell-icon--cyan"><app-icon name="message-square" :size="30" color="#0e7490" /></view>
				<view class="cell-body"><text class="cell-title">帮助与反馈</text></view>
				<text class="cell-arrow">{{ '>' }}</text>
			</view>
			<view class="cell" @click="showAbout">
				<view class="cell-icon cell-icon--green"><app-icon name="info" :size="30" color="#047857" /></view>
				<view class="cell-body"><text class="cell-title">关于津点云</text></view>
				<text class="cell-version">v2.0 · 小程序</text>
			</view>
		</view>

		<view class="logout" @click="onLogout">
			<text class="logout-text">退出登录</text>
		</view>

		<app-tab-bar current="mine" />
	</view>
</template>

<script setup>
import { ref, computed } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import { useUserStore } from '@/store/user.js'
import { useUiModeStore } from '@/store/ui-mode.js'
import { getSystemInfo } from '@/utils/ui/system-info.js'
import { useMenuStore } from '@/store/menu.js'
import { useSubscriptionStore } from '@/store/subscription.js'
import { useSystemStore } from '@/store/system.js'
import { logout } from '@/api/auth.js'
import { redirectAfterLogout } from '@/router/guard.js'
import { getCachedAvatarUrl } from '@/utils/ui/avatar.js'
import AppTabBar from '@/components/app-tab-bar/app-tab-bar.vue'

const userStore = useUserStore()
const uiStore = useUiModeStore()

const largeFontMode = computed(() => uiStore.largeFontMode)
const points = computed(() => uiStore.aiPoints || {})
const publishedCount = computed(() => (uiStore.buildSessions || []).filter((s) => s.phase === 'published').length)
const completePercent = computed(() => Math.min(100, 40 + publishedCount.value * 20))
const notifyEnabled = ref(true)

const avatarUrl = computed(() => getCachedAvatarUrl(userStore.avatarUrl))
const displayName = computed(() => {
	const info = userStore.userInfo || {}
	return info.name || info.realname || info.username || info.nickname || '津点云用户'
})
const loginAccount = computed(() => {
	const info = userStore.userInfo || {}
	return info.username || info.mobile || info.phone || '—'
})
const identity = computed(() => userStore.userInfo?.identity || '')
const companyName = computed(() => userStore.userInfo?.companyName || '')
const systemCount = computed(() => (useSystemStore().accessibleSystems || []).length)

const statusBarHeight = ref(20)
const navBarHeight = ref(44)
try {
	const sys = getSystemInfo()
	statusBarHeight.value = sys.statusBarHeight || 20
	// #ifdef MP-WEIXIN
	const rect = uni.getMenuButtonBoundingClientRect ? uni.getMenuButtonBoundingClientRect() : null
	if (rect && rect.height) {
		navBarHeight.value = rect.height + (rect.top - statusBarHeight.value) * 2
	}
	// #endif
} catch (e) {
	// 默认值
}

const formatPoints = (v) => {
	const n = Number(v || 0)
	return n >= 100 ? Math.round(n).toLocaleString('zh-CN') : (Math.round(n * 10) / 10).toString()
}

onShow(() => {
	uiStore.closeAiSheet()
})

const go = (url) => uni.navigateTo({ url })
const goApproval = () => uni.navigateTo({ url: '/pages/approval/list?approvalType=1' })

const onLargeFontChange = (e) => {
	uiStore.setLargeFontMode(!!e.detail.value)
	uni.showToast({ title: e.detail.value ? '已开启大字版' : '已切回标准版', icon: 'none' })
}

const onNotifyChange = (e) => {
	notifyEnabled.value = !!e.detail.value
	uni.showToast({ title: notifyEnabled.value ? '已开启提醒' : '已关闭提醒', icon: 'none' })
}

const showFeedback = () => {
	uni.showActionSheet({
		itemList: ['使用帮助', '反馈问题', '联系企业管理员'],
		success: (res) => {
			if (res.tapIndex === 0) {
				uni.showModal({
					title: '使用帮助',
					content: '底部中央 AI 按钮可随时唤起 AI 搭建 / 问数 / 报告；「工作」Tab 进入审批与云平台系统；长辈或视力不佳可在「显示与偏好」开启简易大字版。',
					showCancel: false
				})
			} else if (res.tapIndex === 1) {
				uni.showModal({
					title: '反馈问题',
					content: '请在 PC 端津点云平台右上角「帮助与反馈」提交，或将问题截图发给企业管理员。',
					showCancel: false
				})
			} else {
				uni.showModal({
					title: '联系企业管理员',
					content: '套餐续费、权限调整、成员管理等请联系贵企业的津点云管理员处理。',
					showCancel: false
				})
			}
		}
	})
}

const showAbout = () => {
	uni.showModal({
		title: '津点云 · 企业 AI 智造平台',
		content: '低代码 + AI 搭建 + 智能问数 + 报告 + 问卷一体化移动工作台。\n当前为小程序测试版，对接 5174 测试环境。',
		showCancel: false
	})
}

const onLogout = () => {
	uni.showModal({
		title: '退出登录',
		content: '退出后需重新输入账号密码登录',
		success: async (res) => {
			if (!res.confirm) return
			try {
				await logout()
			} catch (e) {
				// 忽略
			}
			userStore.clearAuth()
			useMenuStore().clearMenus()
			useSubscriptionStore().clearSubscription()
			useSystemStore().clearSystems()
			redirectAfterLogout()
		}
	})
}
</script>

<style scoped>
.mine {
	min-height: 100vh;
	background: #f4f6fb;
	padding-bottom: 24rpx;
}

.mine-hero {
	position: relative;
	overflow: hidden;
	padding: 0 28rpx 24rpx;
	background: linear-gradient(170deg, #e6e4ff 0%, #eef3ff 45%, #f4f6fb 100%);
}

.mine-hero-glow {
	position: absolute;
	border-radius: 50%;
	filter: blur(28rpx);
	pointer-events: none;
}

.mine-hero-glow--a {
	width: 320rpx;
	height: 320rpx;
	right: -80rpx;
	top: -40rpx;
	background: radial-gradient(circle, rgba(124, 77, 255, 0.4), rgba(124, 77, 255, 0) 70%);
}

.mine-hero-glow--b {
	width: 280rpx;
	height: 280rpx;
	left: -100rpx;
	top: 220rpx;
	background: radial-gradient(circle, rgba(0, 210, 255, 0.32), rgba(0, 210, 255, 0) 70%);
}

.mine-bar {
	position: relative;
	z-index: 1;
	display: flex;
	align-items: center;
}

.mine-bar-title {
	font-size: 36rpx;
	font-weight: 800;
	color: #0f172a;
}

.profile {
	position: relative;
	z-index: 1;
	display: flex;
	flex-direction: row;
	align-items: center;
	margin-top: 10rpx;
}

.profile-avatar {
	width: 136rpx;
	height: 136rpx;
	border-radius: 50%;
	padding: 6rpx;
	background: linear-gradient(135deg, #7c4dff, #2b6eff, #00d2ff);
	position: relative;
	margin-right: 24rpx;
	box-sizing: border-box;
	flex-shrink: 0;
}

.profile-avatar-img {
	width: 100%;
	height: 100%;
	border-radius: 50%;
	background: #fff;
}

.profile-avatar-edit {
	position: absolute;
	right: 0;
	bottom: 4rpx;
	width: 40rpx;
	height: 40rpx;
	border-radius: 50%;
	background: #fff;
	display: flex;
	align-items: center;
	justify-content: center;
	box-shadow: 0 4rpx 12rpx rgba(15, 23, 42, 0.12);
}

.profile-avatar-edit-text {
	font-size: 22rpx;
	color: #2b6eff;
}

.profile-body {
	flex: 1;
	min-width: 0;
}

.profile-name-row {
	display: flex;
	flex-direction: row;
	align-items: center;
}

.profile-name {
	font-size: 36rpx;
	font-weight: 800;
	color: #0f172a;
	max-width: 320rpx;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.profile-level {
	margin-left: 12rpx;
	padding: 2rpx 12rpx;
	border-radius: 8rpx;
	background: linear-gradient(135deg, #7c4dff, #a78bfa);
}

.profile-level-text {
	font-size: 18rpx;
	color: #fff;
	font-weight: 700;
}

.profile-sub {
	display: block;
	margin-top: 8rpx;
	font-size: 22rpx;
	color: #64748b;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.profile-link {
	display: block;
	margin-top: 6rpx;
	font-size: 22rpx;
	color: #7c4dff;
}

.points-card {
	position: relative;
	z-index: 1;
	margin-top: 26rpx;
	border-radius: 28rpx;
	padding: 28rpx 28rpx;
	background: linear-gradient(135deg, #5b3df5 0%, #7c4dff 55%, #9f7aff 100%);
	box-shadow: 0 16rpx 36rpx rgba(92, 61, 245, 0.32);
	display: flex;
	flex-direction: row;
	align-items: center;
}

.points-left {
	flex: 1;
	min-width: 0;
}

.points-title {
	font-size: 22rpx;
	color: rgba(255, 255, 255, 0.85);
}

.points-num-row {
	display: flex;
	flex-direction: row;
	align-items: baseline;
	margin-top: 8rpx;
}

.points-num {
	font-size: 56rpx;
	font-weight: 800;
	color: #fff;
	line-height: 1;
	letter-spacing: 1rpx;
}

.points-unit {
	font-size: 24rpx;
	color: rgba(255, 255, 255, 0.9);
	margin-left: 8rpx;
}

.points-meta {
	display: block;
	margin-top: 10rpx;
	font-size: 20rpx;
	color: rgba(255, 255, 255, 0.8);
}

.points-btn {
	padding: 14rpx 30rpx;
	border-radius: 999rpx;
	background: #fff;
	margin-left: 16rpx;
}

.points-btn-text {
	font-size: 26rpx;
	font-weight: 700;
	color: #5b3df5;
}

.progress-card {
	position: relative;
	z-index: 1;
	margin-top: 18rpx;
	border-radius: 24rpx;
	background: #fff;
	padding: 24rpx 26rpx;
	display: flex;
	flex-direction: row;
	align-items: center;
	overflow: hidden;
	box-shadow: 0 6rpx 20rpx rgba(15, 23, 42, 0.05);
}

.progress-text {
	flex: 1;
	min-width: 0;
}

.progress-title {
	display: block;
	font-size: 28rpx;
	font-weight: 700;
	color: #0f172a;
}

.progress-desc {
	display: block;
	margin-top: 6rpx;
	font-size: 21rpx;
	color: #64748b;
}

.progress-btn {
	margin-top: 14rpx;
	align-self: flex-start;
	display: inline-flex;
	padding: 8rpx 22rpx;
	border-radius: 999rpx;
	background: linear-gradient(135deg, #7c4dff, #a78bfa);
}

.progress-btn-text {
	font-size: 22rpx;
	color: #fff;
	font-weight: 600;
}

.progress-art {
	width: 180rpx;
	height: 140rpx;
	position: relative;
	flex-shrink: 0;
}

.progress-art-blob {
	position: absolute;
	border-radius: 40% 60% 55% 45%;
}

.progress-art-blob--1 {
	width: 90rpx;
	height: 90rpx;
	left: 10rpx;
	top: 30rpx;
	background: linear-gradient(135deg, #c4b5fd, #a78bfa);
}

.progress-art-blob--2 {
	width: 70rpx;
	height: 70rpx;
	left: 80rpx;
	top: 10rpx;
	background: linear-gradient(135deg, #fde68a, #fbbf24);
	border-radius: 50%;
}

.progress-art-blob--3 {
	width: 64rpx;
	height: 64rpx;
	left: 100rpx;
	top: 70rpx;
	background: linear-gradient(135deg, #a5f3fc, #67e8f9);
	border-radius: 30%;
}

.group {
	margin: 20rpx 28rpx 0;
	background: #fff;
	border-radius: 28rpx;
	padding: 24rpx 24rpx 10rpx;
	box-shadow: 0 6rpx 20rpx rgba(15, 23, 42, 0.04);
}

.group-title {
	display: block;
	font-size: 26rpx;
	font-weight: 700;
	color: #0f172a;
	margin-bottom: 18rpx;
}

.icon-grid {
	display: flex;
	flex-direction: row;
	padding-bottom: 14rpx;
}

.icon-item {
	flex: 1;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.icon-box {
	width: 84rpx;
	height: 84rpx;
	border-radius: 26rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 36rpx;
	margin-bottom: 10rpx;
	color: #fff;
	font-weight: 700;
}

.icon-box--gold { background: linear-gradient(135deg, #f59e0b, #fbbf24); }
.icon-box--purple { background: linear-gradient(135deg, #7c4dff, #a78bfa); }
.icon-box--green { background: linear-gradient(135deg, #10b981, #34d399); }
.icon-box--blue { background: linear-gradient(135deg, #2b6eff, #60a5fa); }

.icon-label {
	font-size: 22rpx;
	color: #334155;
}

.cell {
	display: flex;
	flex-direction: row;
	align-items: center;
	padding: 20rpx 0;
	border-bottom: 1rpx solid #f1f5f9;
}

.cell:last-child {
	border-bottom: none;
}

.cell-icon {
	width: 64rpx;
	height: 64rpx;
	border-radius: 18rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 28rpx;
	margin-right: 18rpx;
	flex-shrink: 0;
}

.cell-icon--indigo { background: #e0e7ff; }
.cell-icon--cyan { background: #cffafe; }
.cell-icon--blue { background: #dbeafe; }
.cell-icon--amber { background: #fef3c7; }
.cell-icon--gray { background: #f1f5f9; }
.cell-icon--green { background: #dcfce7; }

.cell-body { flex: 1; min-width: 0; }

.cell-title {
	display: block;
	font-size: 28rpx;
	font-weight: 600;
	color: #0f172a;
}

.cell-desc {
	display: block;
	margin-top: 4rpx;
	font-size: 21rpx;
	color: #94a3b8;
}

.cell-arrow {
	font-size: 26rpx;
	color: #cbd5e1;
}

.cell-version {
	font-size: 22rpx;
	color: #94a3b8;
}

.logout {
	margin: 28rpx 28rpx 0;
	height: 88rpx;
	border-radius: 44rpx;
	background: #fff;
	border: 1rpx solid #fecdd3;
	display: flex;
	align-items: center;
	justify-content: center;
}

.logout-text {
	font-size: 28rpx;
	color: #e11d48;
	font-weight: 600;
}

.mine--large .profile-name { font-size: 42rpx; }
.mine--large .profile-sub,
.mine--large .profile-link { font-size: 26rpx; }
.mine--large .points-num { font-size: 64rpx; }
.mine--large .points-meta { font-size: 24rpx; }
.mine--large .progress-title { font-size: 32rpx; }
.mine--large .progress-desc { font-size: 25rpx; }
.mine--large .icon-label { font-size: 26rpx; }
.mine--large .cell-title { font-size: 32rpx; }
.mine--large .cell-desc { font-size: 25rpx; }
.mine--large .logout-text { font-size: 32rpx; }
</style>
