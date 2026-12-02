<template>
	<view class="app" :class="{ 'app--scroll-locked': isPageScrollLocked }">
		<view v-if="loading" class="state-wrap">
			<text class="state-text">加载中…</text>
		</view>
		<view v-else-if="loadError" class="state-wrap" @click="onRetryLoad">
			<text class="state-text">{{ loadError }}</text>
			<text v-if="canRetryLoad" class="state-retry">点击重试</text>
		</view>
		<template v-else>
			<scroll-view scroll-y class="container-wrapped">
				<view class="container">
					<view class="form-body">
						<!-- #ifdef H5 -->
						<view v-if="!isFieldCode" class="share-bar" @click="onCopyShareLink">
							<text class="share-bar__text">复制分享链接</text>
						</view>
						<!-- #endif -->
						<SingleFormPage
							:runtime-fields="runtimeFields"
							:editable="editable"
							:form-mode="routeParams.mode"
							empty-text="暂无表单字段"
							:form-data="formData"
						/>
						<view class="form-bottom-space"></view>
					</view>
				</view>
			</scroll-view>

			<view v-if="showFooter" class="submit-btn">
				<button
					class="btn-submit"
					type="primary"
					:disabled="submitting"
					@click="onSubmit"
				>{{ submitting ? '提交中…' : '提交' }}</button>
			</view>

			<view
				v-if="submitting"
				class="form-submit-mask"
				@click.stop
				@touchmove.stop.prevent
			>
				<view class="form-submit-mask__panel">
					<view class="form-submit-mask__spinner" />
					<text class="form-submit-mask__text">提交中…</text>
				</view>
			</view>
		</template>
	</view>
</template>

<script setup>
import { ref, reactive, computed, provide, shallowRef } from 'vue'
import { onLoad, onBackPress } from '@dcloudio/uni-app'
import SingleFormPage from './components/SingleFormPage.vue'
import { useUserStore } from '@/store/user.js'
import {
	fetchFormDefinition,
	fetchColumnEffectiveAccess,
	createFormInstance,
	fetchFormInstanceDetail,
	patchFormInstance,
	parseRecordPayload,
	parseCanCreate,
	buildRuntimeFormShareUrl
} from '@/api/form.js'
import {
	fetchFieldCodeDetail,
	resolveFieldCodeErrorMessage,
	isFieldCodeRetryableError
} from '@/api/field-code.js'
import {
	normalizeQueryValue,
	syncFormRouteHashToUrl,
	mergeLaunchOptionsFromHash,
	FIELD_CODE_QR_TYPE
} from '@/utils/core/entry-url.js'
import { isPageScrollLocked } from '@/utils/ui/page-scroll-lock.js'
import {
	parseDefinitionSchema,
	buildRuntimeFieldList,
	resetFormModel,
	validateFormModel,
	buildSubmitPayload,
	applyRecordToModel,
	pruneHiddenRelationValues,
	canUseRuntimeWidget
} from './runtime-form.js'
import { flattenRuntimeFields } from '@/utils/form-runtime/schema/runtime-field-tree.js'
import { useRuntimeDefaults } from './use-runtime-defaults.js'
import goldenMinimal from '../../../doc/fixtures/golden-minimal.json'
import goldenInputTextVariants from '../../../doc/fixtures/golden-input-text-variants.json'
import goldenTextareaNumber from '../../../doc/fixtures/golden-textarea-number.json'
import goldenDateTime from '../../../doc/fixtures/golden-date-time.json'
import goldenDateRange from '../../../doc/fixtures/golden-date-range.json'
import goldenOptions from '../../../doc/fixtures/golden-options.json'
import goldenRelation from '../../../doc/fixtures/golden-relation.json'
import goldenOrgFields from '../../../doc/fixtures/golden-org-fields.json'
import goldenMediaFields from '../../../doc/fixtures/golden-media-fields.json'
import goldenDividerStyles from '../../../doc/fixtures/golden-divider-styles.json'
import goldenTabsSubform from '../../../doc/fixtures/golden-tabs-subform.json'

const userStore = useUserStore()

const routeParams = reactive({
	systemId: '',
	columnId: '',
	mode: 'create',
	recordId: '',
	kind: '',
	formType: '',
	source: '',
	fixture: '',
	qrType: '',
	shortCode: '',
	title: ''
})

provide('runtimeUploadScope', () => ({
	systemId: routeParams.systemId,
	columnId: routeParams.columnId
}))

const loading = ref(false)
const loadError = ref('')
const lastLoadError = ref(null)
const submitting = ref(false)
const canCreate = ref(false)
const canEdit = ref(false)
const canView = ref(false)
const definitionId = ref('')
const runtimeFields = ref([])
const runtimeFlatFields = shallowRef([])
const formData = reactive({})
const buttonConfig = reactive({ submit: true })

provide('runtimeFlatFields', runtimeFlatFields)

const editable = computed(() => {
	if (routeParams.mode === 'view') return false
	if (routeParams.mode === 'edit') return canEdit.value
	return canCreate.value
})
const isFieldCode = computed(() => routeParams.qrType === FIELD_CODE_QR_TYPE)
const showSubmit = computed(() => editable.value && buttonConfig.submit !== false)
const showFooter = computed(() => showSubmit.value)
const canRetryLoad = computed(() => isFieldCode.value && isFieldCodeRetryableError(lastLoadError.value))

const { initRuntimeDefaults } = useRuntimeDefaults({
	runtimeFields,
	formData,
	mode: computed(() => routeParams.mode),
	editable
})

const applySchemaToForm = async (fieldSchema, buttons, title) => {
	const fields = buildRuntimeFieldList(fieldSchema)
	runtimeFields.value = fields
	runtimeFlatFields.value = flattenRuntimeFields(fields)
	resetFormModel(fields, formData, runtimeFlatFields.value)
	pruneHiddenRelationValues(fields, formData, routeParams.mode || 'create', runtimeFlatFields.value)

	if (title) {
		uni.setNavigationBarTitle({ title })
	}

	buttonConfig.submit = buttons.submit !== false

	if (!fields.length) {
		loadError.value = '暂无表单字段'
		return
	}

	if (!canUseRuntimeWidget(fields)) {
		loadError.value = '该表单含暂未支持的字段类型'
		return
	}

	if (routeParams.mode === 'create' && editable.value) {
		try {
			await initRuntimeDefaults()
		} catch (e) {
			console.warn('[runtime-form] initRuntimeDefaults failed', e)
		}
	}
}

function formatLoadError(error, fallback) {
	const message = String(error?.message || '').trim()
	if (/timeout/i.test(message)) {
		return '网络请求超时，请检查网络或稍后重试'
	}
	return message || fallback
}

const loadDefinition = async () => {
	const payload = await fetchFormDefinition(routeParams.systemId, routeParams.columnId)
	const { title, fieldSchema, buttonConfig: buttons, definitionId: defId } = parseDefinitionSchema(payload)

	definitionId.value = defId ? String(defId) : ''

	await applySchemaToForm(fieldSchema, buttons, title)

	if (!definitionId.value && !routeParams.fixture) {
		loadError.value = '未获取到表单 definition_id'
	}
}

const loadFixtureDefinition = async (fixtureName) => {
	const fixtures = {
		'golden-minimal': goldenMinimal,
		'golden-input-text-variants': goldenInputTextVariants,
		'golden-textarea-number': goldenTextareaNumber,
		'golden-date-time': goldenDateTime,
		'golden-date-range': goldenDateRange,
		'golden-options': goldenOptions,
		'golden-relation': goldenRelation,
		'golden-org-fields': goldenOrgFields,
		'golden-media-fields': goldenMediaFields,
		'golden-divider-styles': goldenDividerStyles,
		'golden-tabs-subform': goldenTabsSubform
	}
	const schema = fixtures[fixtureName]
	if (!schema) {
		loadError.value = `未知 fixture: ${fixtureName}`
		return
	}

	definitionId.value = 'fixture'
	await applySchemaToForm(schema.fieldSchema, schema.formSchema?.buttonConfig || {}, schema.formSchema?.title || '')
}

const parseRecordAccess = (payload, mode) => {
	const data = payload?.data || payload?.access || payload?.permissions || payload || {}
	if (mode === 'view') {
		return data.can_read === true || data.canRead === true || data.can_view !== false
	}
	return data.can_mutate === true || data.canMutate === true || data.can_edit === true
}

const loadCreatePage = async () => {
	loading.value = true
	loadError.value = ''
	canCreate.value = false
	runtimeFields.value = []
	definitionId.value = ''

	try {
		if (routeParams.fixture) {
			canCreate.value = true
			await loadFixtureDefinition(routeParams.fixture)
			return
		}

		if (!routeParams.systemId || !routeParams.columnId) {
			loadError.value = '缺少 systemId 或 columnId'
			return
		}

		const accessPayload = await fetchColumnEffectiveAccess(
			routeParams.systemId,
			routeParams.columnId
		)
		canCreate.value = parseCanCreate(accessPayload)
		if (!canCreate.value) {
			loadError.value = '暂无新增权限'
			return
		}

		await loadDefinition()
	} catch (e) {
		runtimeFields.value = []
		if (e?.statusCode === 403) {
			loadError.value = '暂无权限访问该表单'
			return
		}
		loadError.value = formatLoadError(e, '加载表单失败')
	} finally {
		loading.value = false
	}
}

const syncFieldCodeRouteMeta = (payload = {}) => {
	if (payload.systemId) routeParams.systemId = String(payload.systemId)
	if (payload.columnId) routeParams.columnId = String(payload.columnId)
	if (payload.recordId) routeParams.recordId = String(payload.recordId)
}

const loadFieldCodePage = async () => {
	routeParams.mode = 'view'

	if (!routeParams.shortCode) {
		loadError.value = '链接无效，缺少 shortCode'
		lastLoadError.value = null
		return
	}

	loading.value = true
	loadError.value = ''
	lastLoadError.value = null
	canView.value = false
	runtimeFields.value = []
	definitionId.value = ''

	try {
		const payload = await fetchFieldCodeDetail(routeParams.shortCode)
		syncFieldCodeRouteMeta(payload)

		const { title, fieldSchema, definitionId: defId } = parseDefinitionSchema(payload.definition || {})
		definitionId.value = defId ? String(defId) : ''
		canView.value = true

		await applySchemaToForm(fieldSchema, { submit: false }, title || routeParams.title)
		if (loadError.value) return

		applyRecordToModel(runtimeFields.value, parseRecordPayload(payload.record), formData)
		syncFormRouteHashToUrl(routeParams)
	} catch (e) {
		runtimeFields.value = []
		lastLoadError.value = e
		loadError.value = resolveFieldCodeErrorMessage(e)
	} finally {
		loading.value = false
	}
}

const loadRecordPage = async () => {
	if (!routeParams.systemId || !routeParams.columnId || !routeParams.recordId) {
		loadError.value = '缺少 systemId、columnId 或 recordId'
		return
	}

	loading.value = true
	loadError.value = ''
	canEdit.value = false
	canView.value = false
	runtimeFields.value = []
	definitionId.value = ''

	try {
		const accessPayload = await fetchColumnEffectiveAccess(
			routeParams.systemId,
			routeParams.columnId
		)
		const allowed = parseRecordAccess(accessPayload, routeParams.mode)
		if (routeParams.mode === 'edit') {
			canEdit.value = allowed
			if (!canEdit.value) {
				loadError.value = '暂无编辑权限'
				return
			}
		} else {
			canView.value = allowed
			if (!canView.value) {
				loadError.value = '暂无查看权限'
				return
			}
		}

		await loadDefinition()

		const recordPayload = await fetchFormInstanceDetail({
			systemId: routeParams.systemId,
			columnId: routeParams.columnId,
			definitionId: definitionId.value,
			mongoInstanceId: routeParams.recordId
		})
		const recordValues = parseRecordPayload(recordPayload)
		applyRecordToModel(runtimeFields.value, recordValues, formData)
		pruneHiddenRelationValues(runtimeFields.value, formData, routeParams.mode, runtimeFlatFields.value)
		if (routeParams.mode === 'edit' && canEdit.value) {
			try {
				await initRuntimeDefaults()
			} catch (e) {
				console.warn('[runtime-form] initRuntimeDefaults failed', e)
			}
		}
	} catch (e) {
		runtimeFields.value = []
		if (e?.statusCode === 403) {
			loadError.value = routeParams.mode === 'edit' ? '暂无编辑权限' : '暂无查看权限'
			return
		}
		if (e?.statusCode === 404) {
			loadError.value = '记录不存在或已被删除'
			return
		}
		loadError.value = formatLoadError(e, '加载表单数据失败')
	} finally {
		loading.value = false
	}
}

const validateForm = () => {
	const result = validateFormModel(runtimeFields.value, formData, runtimeFlatFields.value)
	if (!result.ok) {
		uni.showToast({ title: result.message, icon: 'none' })
		return false
	}
	return true
}

const submitForm = async () => {
	if (submitting.value) return
	if (!validateForm()) return

	submitting.value = true
	try {
		const { root_values, subform_values } = buildSubmitPayload(
			runtimeFields.value,
			formData,
			runtimeFlatFields.value
		)
		if (routeParams.fixture) {
			console.log('[fixture submit]', { root_values, subform_values })
			uni.showToast({
				title: 'fixture 提交成功',
				icon: 'success'
			})
			setTimeout(() => {
				submitting.value = false
			}, 800)
			return
		}
		if (routeParams.mode === 'edit') {
			await patchFormInstance({
				systemId: routeParams.systemId,
				columnId: routeParams.columnId,
				definitionId: definitionId.value,
				mongoInstanceId: routeParams.recordId,
				submit_mode: 'submit',
				root_values,
				subform_values
			})
		} else {
			await createFormInstance({
				systemId: routeParams.systemId,
				columnId: routeParams.columnId,
				definitionId: definitionId.value,
				submit_mode: 'submit',
				root_values,
				subform_values
			})
		}
		uni.showToast({
			title: routeParams.mode === 'edit' ? '保存成功' : '提交成功',
			icon: 'success'
		})
		setTimeout(() => {
			uni.reLaunch({ url: '/pages/home/index' })
		}, 500)
	} catch (e) {
		submitting.value = false
		uni.showToast({ title: e?.message || '操作失败', icon: 'none' })
	}
}

const onSubmit = () => submitForm()

const onRetryLoad = () => {
	if (!canRetryLoad.value || loading.value) return
	loadFieldCodePage()
}

const onCopyShareLink = () => {
	const url = buildRuntimeFormShareUrl({ ...routeParams }, userStore.companyId)
	if (!url) {
		uni.showToast({ title: '无法生成分享链接', icon: 'none' })
		return
	}
	uni.setClipboardData({
		data: url,
		success: () => {
			uni.showToast({ title: '链接已复制', icon: 'success' })
		},
		fail: () => {
			uni.showToast({ title: '复制失败', icon: 'none' })
		}
	})
}

onLoad((options) => {
	const launchOptions = mergeLaunchOptionsFromHash(options || {})
	Object.assign(routeParams, {
		systemId: normalizeQueryValue(launchOptions?.systemId || launchOptions?.system_id || ''),
		columnId: normalizeQueryValue(launchOptions?.columnId || launchOptions?.column_id || ''),
		mode: normalizeQueryValue(launchOptions?.mode || 'create') || 'create',
		recordId: normalizeQueryValue(launchOptions?.recordId || launchOptions?.record_id || ''),
		kind: normalizeQueryValue(launchOptions?.kind || ''),
		formType: normalizeQueryValue(launchOptions?.formType || launchOptions?.form_type || ''),
		source: normalizeQueryValue(launchOptions?.source || ''),
		fixture: normalizeQueryValue(launchOptions?.fixture || ''),
		qrType: normalizeQueryValue(launchOptions?.qrType || launchOptions?.qr_type || ''),
		shortCode: normalizeQueryValue(launchOptions?.shortCode || launchOptions?.short_code || ''),
		title: normalizeQueryValue(launchOptions?.title || '')
	})
	syncFormRouteHashToUrl(routeParams)

	if (routeParams.qrType === FIELD_CODE_QR_TYPE) {
		loadFieldCodePage()
	} else if (routeParams.mode === 'edit' || routeParams.mode === 'view') {
		loadRecordPage()
	} else {
		loadCreatePage()
	}
})

onBackPress(() => false)
</script>

<style scoped lang="scss">
@import '@/styles/project-form-shared.scss';

.app {
	min-height: 100vh;
	background: #f4f7fa;
	display: flex;
	flex-direction: column;
}

.container-wrapped {
	flex: 1;
	height: 0;
	background: #f4f7fa;
}

.app--scroll-locked .container-wrapped {
	pointer-events: none;
	touch-action: none;
}

.container {
	padding: 8rpx 24rpx 16rpx;
	box-sizing: border-box;
	background: #f4f7fa;
}

.form-body {
	min-height: 200rpx;
	background: #f4f7fa;
}

.form-bottom-space {
	height: calc(152rpx + env(safe-area-inset-bottom));
}

.state-wrap {
	display: flex;
	align-items: center;
	justify-content: center;
	min-height: 60vh;
	padding: 48rpx;
}

.state-text {
	font-size: 28rpx;
	color: #969799;
	text-align: center;
	line-height: 1.5;
}

.state-retry {
	margin-top: 16rpx;
	font-size: 26rpx;
	color: #1989fa;
	line-height: 1.4;
}

.share-bar {
	display: flex;
	align-items: center;
	justify-content: flex-end;
	height: 68rpx;
	margin-bottom: 4rpx;
	padding: 0 4rpx;
	background: transparent;
}

.share-bar__text {
	font-size: 26rpx;
	color: #1989fa;
	line-height: 1.2;
}

.submit-btn {
	position: fixed;
	left: 0;
	right: 0;
	bottom: 0;
	padding: 16rpx 32rpx;
	padding-bottom: calc(16rpx + env(safe-area-inset-bottom));
	background: #fff;
	border-top: 1rpx solid #eeeeee;
	z-index: 10;
	box-sizing: border-box;
}

.btn-submit {
	width: 100%;
	height: 84rpx;
	line-height: 84rpx;
	font-size: 30rpx;
	font-weight: 500;
	border-radius: 42rpx;
	background: #1989fa !important;
	border: none;
}

.form-submit-mask {
	position: fixed;
	left: 0;
	right: 0;
	top: 0;
	bottom: 0;
	z-index: 10001;
	display: flex;
	align-items: center;
	justify-content: center;
	background: rgba(0, 0, 0, 0.35);
	box-sizing: border-box;
}

.form-submit-mask__panel {
	display: flex;
	flex-direction: column;
	align-items: center;
	min-width: 240rpx;
	padding: 40rpx 48rpx;
	background: #fff;
	border-radius: 16rpx;
	box-sizing: border-box;
}

.form-submit-mask__spinner {
	width: 56rpx;
	height: 56rpx;
	border: 4rpx solid #e5e7eb;
	border-top-color: #1989fa;
	border-radius: 50%;
	animation: form-submit-spin 0.8s linear infinite;
}

.form-submit-mask__text {
	margin-top: 24rpx;
	font-size: 28rpx;
	color: #323233;
	line-height: 1.4;
}

@keyframes form-submit-spin {
	to {
		transform: rotate(360deg);
	}
}
</style>
