<template>
	<view class="rt-editor" :style="{ minHeight: `${minHeightPx}px` }">
		<Toolbar
			v-if="editorRef && showToolbar"
			class="rt-editor__toolbar"
			:editor="editorRef"
			:default-config="toolbarConfig"
		/>
		<Editor
			v-model="htmlValue"
			class="rt-editor__editor"
			:default-config="editorConfig"
			@on-created="handleCreated"
		/>
	</view>
</template>

<script setup>
import { computed, onBeforeUnmount, shallowRef, watch } from 'vue'
import { Editor, Toolbar } from '@wangeditor/editor-for-vue'
import '@wangeditor/editor/dist/css/style.css'
import {
	buildRichTextEditorConfig,
	normalizeRichTextEditorHtml
} from '@/utils/field/rich-text-editor-config.js'
import { createRichTextOssUploadHandlers } from '@/utils/field/rich-text-oss-upload.js'

const props = defineProps({
	modelValue: {
		type: String,
		default: ''
	},
	minHeight: {
		type: Number,
		default: 240
	},
	placeholder: {
		type: String,
		default: '请输入内容'
	},
	readonly: {
		type: Boolean,
		default: false
	},
	showToolbar: {
		type: Boolean,
		default: true
	},
	resolveBizId: {
		type: Function,
		default: (tag) => tag
	}
})

const emit = defineEmits(['update:modelValue'])

const editorRef = shallowRef(null)
const htmlValue = computed({
	get: () => props.modelValue || '',
	set: (val) => emit('update:modelValue', val || '')
})

const minHeightPx = computed(() => {
	const v = Number(props.minHeight ?? 240)
	return Number.isFinite(v) ? Math.max(160, v) : 240
})

const toolbarConfig = computed(() => ({}))

const uploadHandlers = computed(() => createRichTextOssUploadHandlers(props.resolveBizId))

const editorConfig = computed(() =>
	buildRichTextEditorConfig({
		placeholder: props.placeholder,
		readonly: props.readonly,
		imageUploadHandler: uploadHandlers.value.imageUploadHandler,
		videoUploadHandler: uploadHandlers.value.videoUploadHandler
	})
)

function handleCreated(editor) {
	editorRef.value = editor
	const next = normalizeRichTextEditorHtml(props.modelValue)
	if (!next && normalizeRichTextEditorHtml(editor.getHtml())) {
		editor.clear()
	}
}

watch(
	() => props.modelValue,
	(next) => {
		const editor = editorRef.value
		if (!editor) return
		const nextHtml = normalizeRichTextEditorHtml(next)
		const currentHtml = normalizeRichTextEditorHtml(editor.getHtml())
		if (nextHtml === currentHtml) return
		if (!nextHtml) {
			editor.clear()
			return
		}
		editor.setHtml(String(next ?? ''))
	}
)

onBeforeUnmount(() => {
	const editor = editorRef.value
	if (editor) editor.destroy()
	editorRef.value = null
})
</script>

<style scoped lang="scss">
.rt-editor {
	border: 1rpx solid #e5e7eb;
	border-radius: 12rpx;
	overflow: hidden;
	background: #fff;
	display: flex;
	flex-direction: column;
	width: 100%;
	box-sizing: border-box;
}

.rt-editor__toolbar {
	border-bottom: 1rpx solid #e5e7eb;
	flex-shrink: 0;
	overflow-x: auto;
	-webkit-overflow-scrolling: touch;
}

.rt-editor__editor {
	flex: 1;
	min-height: 0;
	overflow: hidden;
}
</style>
