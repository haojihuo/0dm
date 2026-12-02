<template>
	<view class="node">
		<view
			class="node-content"
			:style="{ paddingLeft: depth * 20 + 'px' }"
			@click="toggle"
		>
			<view class="node-content-left">
				<app-image
					v-if="hasChildren"
					class="caret"
					:class="{ open: caretOpen }"
					:src="caretIconSrc"
					mode="aspectFit"
					:preview="false"
				/>
				<text>{{ node.name }}</text>
			</view>
			<view>
				<text
					v-if="isLeaf"
					class="node-content-int"
					@click.stop="intClick"
				>进入{{ '>' }}</text>
			</view>
		</view>
		<view v-if="showChildren" class="children">
			<TreeNode
				v-for="(child, index) in node.children"
				:key="child.id || index"
				:node="child"
				:depth="depth + 1"
				:system-id="systemId"
				:system-name="systemName"
				:search-active="searchActive"
			/>
		</view>
	</view>
</template>

<script setup>
import { ref, computed } from 'vue'
import TreeNode from './tree-node.vue'
import { isRuntimeLeafNode } from '@/utils/app/system-column.js'
import { buildUniappPageUrl } from '@/utils/core/entry-url.js'

defineOptions({
	name: 'TreeNode',
	options: {
		virtualHost: true
	}
})

/** 微信小程序需显式引用静态资源路径 */
const caretIconSrc = '/static/images/jiantou.png'

const props = defineProps({
	node: {
		type: Object,
		required: true
	},
	depth: {
		type: Number,
		default: 1
	},
	systemId: {
		type: String,
		default: ''
	},
	systemName: {
		type: String,
		default: ''
	},
	/** 搜索中：自动展开有子节点路径，且不改动用户折叠状态（清空搜索后恢复） */
	searchActive: {
		type: Boolean,
		default: false
	}
})

const isOpen = ref(false)

const hasChildren = computed(() => {
	return props.node.children && props.node.children.length > 0
})

const isLeaf = computed(() => isRuntimeLeafNode(props.node))

/** 搜索时始终展开有子节点；非搜索时用用户点击状态 */
const showChildren = computed(() => {
	if (!hasChildren.value) return false
	if (props.searchActive) return true
	return isOpen.value
})

const caretOpen = computed(() => {
	if (props.searchActive && hasChildren.value) return true
	return isOpen.value
})

const toggle = () => {
	if (props.searchActive) {
		return
	}
	if (hasChildren.value) {
		isOpen.value = !isOpen.value
		return
	}
	if (isLeaf.value) {
		intClick()
	}
}

const intClick = () => {
	if (!isLeaf.value) return
	const columnId = props.node.column_id ?? props.node.id ?? ''
	const kind = props.node.kind || 'form'
	const baseParams = {
		systemId: props.systemId,
		columnId,
		title: props.node.name || ''
	}

	if (kind === 'dashboard') {
		uni.navigateTo({
			url: buildUniappPageUrl('/pages/single/dashboard/index', baseParams)
		})
		return
	}

	if (kind === 'aggregate') {
		uni.navigateTo({
			url: buildUniappPageUrl('/pages/single/aggregate/index', baseParams)
		})
		return
	}

	uni.navigateTo({
		url: buildUniappPageUrl('/pages/single/form/page', {
			...baseParams,
			mode: 'create',
			kind,
			formType: props.node.formType || '',
			source: 'cube'
		})
	})
}
</script>

<style scoped>
.node {
	font-size: 28rpx;
	transition: all 0.3s;
}

.node-content {
	padding: 12px 10px;
	display: flex;
	align-items: center;
	justify-content: space-between;
	border-bottom: 1px solid #f7f8fa;
	border-radius: 5px;
}

.node-content-left {
	display: flex;
	align-items: center;
	flex: 1;
	min-width: 0;
}

.caret {
	width: 15px;
	height: 15px;
	margin-right: 10px;
	flex-shrink: 0;
	transition: transform 0.3s;
}

.caret.open {
	transform: rotate(90deg);
}

.node-content-int {
	margin-right: 10px;
	color: #1989fa;
	flex-shrink: 0;
}

.children {
	overflow: hidden;
}
</style>
