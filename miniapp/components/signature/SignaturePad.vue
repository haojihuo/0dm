<template>
	<view class="signature-pad">
		<canvas
			type="2d"
			id="signaturePadCanvas"
			class="signature-pad__canvas"
			@touchstart.stop.prevent="onTouchStart"
			@touchmove.stop.prevent="onTouchMove"
			@touchend.stop.prevent="onTouchEnd"
			@mousedown.stop.prevent="onMouseDown"
			@mousemove.stop.prevent="onMouseMove"
			@mouseup.stop.prevent="onMouseUp"
			@mouseleave.stop.prevent="onMouseUp"
		/>
	</view>
</template>

<script setup>
import { ref, getCurrentInstance } from 'vue'

const emit = defineEmits(['change'])

const componentInstance = getCurrentInstance()
const hasSignature = ref(false)

let canvasNode = null
let ctx = null
let isDrawing = false
let lastX = 0
let lastY = 0
let canvasWidth = 0
let canvasHeight = 0

const getPoint = (e) => {
	const touch = e.touches?.[0] || e.changedTouches?.[0]
	if (touch) {
		return { x: touch.x, y: touch.y }
	}

	if (canvasNode?.getBoundingClientRect) {
		const rect = canvasNode.getBoundingClientRect()
		const clientX = e.clientX ?? e.detail?.x ?? e.offsetX ?? 0
		const clientY = e.clientY ?? e.detail?.y ?? e.offsetY ?? 0
		return {
			x: clientX - rect.left,
			y: clientY - rect.top
		}
	}

	return {
		x: e.offsetX ?? e.detail?.x ?? 0,
		y: e.offsetY ?? e.detail?.y ?? 0
	}
}

const drawLine = (x, y) => {
	ctx.beginPath()
	ctx.moveTo(lastX, lastY)
	ctx.lineTo(x, y)
	ctx.stroke()
	lastX = x
	lastY = y
	if (!hasSignature.value) {
		setHasSignature(true)
	}
}

const setupCanvas = (node, width, height) => {
	canvasNode = node
	ctx = canvasNode.getContext('2d')

	const dpr = uni.getSystemInfoSync().pixelRatio || 1
	canvasWidth = width
	canvasHeight = height
	canvasNode.width = canvasWidth * dpr
	canvasNode.height = canvasHeight * dpr
	ctx.scale(dpr, dpr)

	ctx.fillStyle = '#fff'
	ctx.fillRect(0, 0, canvasWidth, canvasHeight)
	ctx.strokeStyle = '#000'
	ctx.lineWidth = 2
	ctx.lineCap = 'round'
	ctx.lineJoin = 'round'

	setHasSignature(false)
}

const init = () => {
	if (!componentInstance) return

	const query = uni.createSelectorQuery().in(componentInstance)
	query.select('#signaturePadCanvas')
		.fields({ node: true, size: true })
		.exec((res) => {
			if (res[0]?.node && res[0].width && res[0].height) {
				setupCanvas(res[0].node, res[0].width, res[0].height)
				return
			}

			// H5 兜底：部分环境下 fields({ node: true }) 拿不到节点
			// #ifdef H5
			const el = document.getElementById('signaturePadCanvas')
			if (el) {
				const rect = el.getBoundingClientRect()
				const width = rect.width || el.clientWidth || 300
				const height = rect.height || el.clientHeight || 200
				setupCanvas(el, width, height)
			}
			// #endif
		})
}

const setHasSignature = (value) => {
	hasSignature.value = value
	emit('change', value)
}

const onTouchStart = (e) => {
	if (!ctx) return
	isDrawing = true
	const { x, y } = getPoint(e)
	lastX = x
	lastY = y
}

const onTouchMove = (e) => {
	if (!isDrawing || !ctx) return
	const { x, y } = getPoint(e)
	drawLine(x, y)
}

const onTouchEnd = () => {
	isDrawing = false
}

const onMouseDown = (e) => {
	if (!ctx) return
	isDrawing = true
	const { x, y } = getPoint(e)
	lastX = x
	lastY = y
}

const onMouseMove = (e) => {
	if (!isDrawing || !ctx) return
	const { x, y } = getPoint(e)
	drawLine(x, y)
}

const onMouseUp = () => {
	isDrawing = false
}

const clear = () => {
	if (!ctx || !canvasNode) return
	ctx.clearRect(0, 0, canvasWidth, canvasHeight)
	ctx.fillStyle = '#fff'
	ctx.fillRect(0, 0, canvasWidth, canvasHeight)
	ctx.strokeStyle = '#000'
	setHasSignature(false)
}

const exportBase64 = () => {
	return new Promise((resolve, reject) => {
		if (!hasSignature.value) {
			reject(new Error('请先签署您的姓名'))
			return
		}
		if (!canvasNode) {
			reject(new Error('签名板未就绪'))
			return
		}

		if (typeof canvasNode.toDataURL === 'function') {
			resolve(canvasNode.toDataURL('image/png'))
			return
		}

		uni.canvasToTempFilePath({
			canvas: canvasNode,
			success: (res) => {
				// #ifdef MP
				uni.getFileSystemManager().readFile({
					filePath: res.tempFilePath,
					encoding: 'base64',
					success: (fileRes) => {
						resolve(`data:image/png;base64,${fileRes.data}`)
					},
					fail: reject
				})
				// #endif
				// #ifndef MP
				resolve(res.tempFilePath)
				// #endif
			},
			fail: reject
		})
	})
}

const confirm = () => exportBase64()

defineExpose({
	init,
	clear,
	confirm,
	hasSignature
})
</script>

<style scoped>
.signature-pad {
	width: 100%;
	height: 100%;
}

.signature-pad__canvas {
	width: 100%;
	height: 100%;
	display: block;
}
</style>
