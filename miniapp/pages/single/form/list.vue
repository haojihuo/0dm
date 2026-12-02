<template>
	<view class="placeholder-page">
		<text class="placeholder-text">列表页正在研发中…</text>
	</view>
</template>

<script setup>
import { onLoad } from '@dcloudio/uni-app'

onLoad((options) => {
	const title = decodeURIComponent(options.title || '')
	if (title) {
		uni.setNavigationBarTitle({ title })
	}
})
</script>

<style scoped>
.placeholder-page {
	min-height: 100vh;
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 48rpx;
	background: #f5f7fb;
}

.placeholder-text {
	font-size: 28rpx;
	color: #969799;
	text-align: center;
	line-height: 1.6;
}
</style>
