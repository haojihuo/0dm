<template>
	<view class="sdp-page">
		<OrgPickerNavBar title="选择数据" @back="onCancel" @confirm="onConfirm" />

		<view class="sdp-page__main">
			<view class="sdp-page__search">
				<input
					v-model="searchKeyword"
					class="sdp-page__search-input"
					placeholder="搜索数据"
					confirm-type="search"
				/>
			</view>
			<text v-if="filterHint" class="sdp-page__hint">{{ filterHint }}</text>
			<text v-if="loadLimitHint" class="sdp-page__hint sdp-page__hint--warn">{{ loadLimitHint }}</text>

			<view v-if="loadError" class="sdp-page__state">{{ loadError }}</view>
			<view v-else-if="!flatColumns.length" class="sdp-page__state">请先在设计器中配置显示字段</view>
			<scroll-view v-else scroll-y class="sdp-page__list" :style="listStyle">
				<scroll-view scroll-x class="sdp-page__table-scroll">
					<view class="sdp-page__table">
						<view v-if="hasGroupedHeader" class="sdp-page__head-group">
							<view class="sdp-page__tr">
								<text class="sdp-page__th sdp-page__th--select">选择</text>
								<template v-for="(group, gi) in pickerTableGroups" :key="`g-${gi}`">
									<text
										v-if="group.kind === 'root'"
										class="sdp-page__th sdp-page__th--root"
									>{{ group.column.label }}</text>
									<text
										v-else
										class="sdp-page__th sdp-page__th--group"
										:style="{ minWidth: `${group.columns.length * 120}rpx` }"
									>{{ group.label }}</text>
								</template>
							</view>
							<view class="sdp-page__tr">
								<text class="sdp-page__th sdp-page__th--select sdp-page__th--ghost"></text>
								<template v-for="(group, gi) in pickerTableGroups" :key="`sg-${gi}`">
									<text
										v-for="col in (group.kind === 'subform' ? group.columns : [])"
										:key="col.key"
										class="sdp-page__th sdp-page__th--sub"
									>{{ col.label }}</text>
								</template>
							</view>
						</view>
						<view v-else class="sdp-page__tr sdp-page__tr--head">
							<text class="sdp-page__th sdp-page__th--select">选择</text>
							<text v-for="col in flatColumns" :key="col.key" class="sdp-page__th">{{ col.label }}</text>
						</view>

						<view
							v-for="(line, idx) in displayLines"
							:key="`${line.mongoInstanceId}-${idx}`"
							class="sdp-page__tr sdp-page__body-row"
							:class="{
								'sdp-page__body-row--selected': selectedSingleId === line.mongoInstanceId,
								'sdp-page__body-row--sub': hasSubformBodyRows && !line.isFirstLine
							}"
							@click="selectRecord(line.mongoInstanceId)"
						>
							<view class="sdp-page__td sdp-page__td--select">
								<text
									v-if="!hasSubformBodyRows || line.isFirstLine"
									class="sdp-page__radio"
									:class="{ 'sdp-page__radio--checked': selectedSingleId === line.mongoInstanceId }"
								></text>
							</view>
							<template v-if="hasSubformBodyRows">
								<template v-for="(group, gi) in pickerTableGroups" :key="`bg-${gi}`">
									<text
										v-if="group.kind === 'root' && line.isFirstLine"
										class="sdp-page__td"
									>{{ line.rootCells[group.column.key] || '' }}</text>
									<template v-else-if="group.kind === 'subform'">
										<text
											v-for="col in group.columns"
											:key="col.key"
											class="sdp-page__td"
										>{{ line.subformCells[col.key] || '' }}</text>
									</template>
								</template>
							</template>
							<template v-else>
								<text
									v-for="col in flatColumns"
									:key="col.key"
									class="sdp-page__td"
								>{{ line.flatCells[col.key] || '' }}</text>
							</template>
						</view>

						<view v-if="!displayLines.length && !loading" class="sdp-page__empty">没有可选择的数据</view>
					</view>
				</scroll-view>
			</scroll-view>

			<view v-if="flatColumns.length && total > pageSize" class="sdp-page__pager">
				<text class="sdp-page__pager-btn" :class="{ 'sdp-page__pager-btn--disabled': page <= 1 }" @click="prevPage">上一页</text>
				<text class="sdp-page__pager-info">{{ page }} / {{ totalPages }}</text>
				<text class="sdp-page__pager-btn" :class="{ 'sdp-page__pager-btn--disabled': page >= totalPages }" @click="nextPage">下一页</text>
			</view>

			<OrgPickerLoadingMask v-if="loading || tableLoading" />
		</view>
	</view>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { onMounted } from 'vue'
import { getNavLayout } from '@/utils/ui/nav.js'
import {
	fetchFormDesignerDisplayFields,
	fetchFormInstanceDetail,
	fetchFormInstanceList
} from '@/api/form.js'
import {
	SELECT_DATA_PICKER_MAX_RECORDS,
	applySelectDataFillRulesFromDetails,
	buildDialogFieldBySchemaId,
	buildPickerTableGroups,
	buildSelectDataStoredValue,
	expandPickerRecordsToDisplayLines,
	filterPickerRecordsByKeyword,
	flattenPickerTableColumns,
	indexDisplayFieldItems,
	instanceMatchesSelectDataFilters,
	itemToDetailShape,
	pickerNeedsSubformDetail,
	pickerTableHasSubformRows,
	readSelectDataSpecialSettings,
	sortPickerRecordsByField
} from '@/utils/form-runtime/select-data/select-data-runtime-utils.js'
import OrgPickerNavBar from '@/components/org-picker/OrgPickerNavBar.vue'
import OrgPickerLoadingMask from '@/components/org-picker/OrgPickerLoadingMask.vue'

const DETAIL_FETCH_CONCURRENCY = 8
const PAGER_HEIGHT = 48

const props = defineProps({
	specialSettings: { type: Object, default: () => ({}) },
	formModel: { type: Object, default: () => ({}) },
	fields: { type: Array, default: () => [] },
	systemId: { type: [String, Number], default: '' },
	columnId: { type: [String, Number], default: '' },
	ownerSubformKey: { type: String, default: '' }
})

const emit = defineEmits(['confirm', 'cancel'])

const loading = ref(true)
const tableLoading = ref(false)
const loadError = ref('')
const displayFieldItems = ref([])
const sourceDefinitionId = ref(null)
const searchKeyword = ref('')
const page = ref(1)
const pageSize = ref(20)
const loadedRecords = ref([])
const sourceTotal = ref(0)
const selectedSingleId = ref('')

const { statusBarHeight, navBarHeight } = getNavLayout()
const listStyle = computed(() => {
	const sys = uni.getSystemInfoSync()
	const windowHeight = Number(sys.windowHeight || sys.screenHeight || 667)
	const searchBlock = 56
	const pagerBlock = total.value > pageSize.value ? PAGER_HEIGHT : 0
	const height = windowHeight - statusBarHeight - navBarHeight - searchBlock - pagerBlock
	return { height: `${Math.max(height, 200)}px` }
})

const settings = computed(() => readSelectDataSpecialSettings(props.specialSettings))

const pickerTableGroups = computed(() =>
	buildPickerTableGroups(displayFieldItems.value, settings.value.selectedDisplayFields)
)

const flatColumns = computed(() => flattenPickerTableColumns(pickerTableGroups.value))
const hasGroupedHeader = computed(() => pickerTableGroups.value.some((g) => g.kind === 'subform'))
const hasSubformBodyRows = computed(() => pickerTableHasSubformRows(pickerTableGroups.value))
const fieldIndexes = computed(() => indexDisplayFieldItems(displayFieldItems.value))

const dialogFieldBySchemaId = computed(() => buildDialogFieldBySchemaId(props.fields))

const sortedRecords = computed(() =>
	sortPickerRecordsByField(loadedRecords.value, {
		sortFieldPath: settings.value.sortField,
		sortOrder: settings.value.sortOrder,
		fieldByPath: fieldIndexes.value.byPath
	})
)

const matchedRecords = computed(() =>
	filterPickerRecordsByKeyword(sortedRecords.value, pickerTableGroups.value, searchKeyword.value)
)

const total = computed(() => matchedRecords.value.length)
const totalPages = computed(() => Math.max(1, Math.ceil(total.value / pageSize.value)))

const pagedRecords = computed(() => {
	const start = (page.value - 1) * pageSize.value
	return matchedRecords.value.slice(start, start + pageSize.value)
})

const displayLines = computed(() =>
	expandPickerRecordsToDisplayLines(pagedRecords.value, pickerTableGroups.value)
)

const filterHint = computed(() => {
	const count = settings.value.filters.length
	if (!count) return ''
	return `已应用 ${count} 条过滤条件（${settings.value.filterMatchMode === 'any' ? '满足任一' : '满足全部'}）`
})

const loadLimitHint = computed(() =>
	sourceTotal.value > SELECT_DATA_PICKER_MAX_RECORDS
		? `数据源共 ${sourceTotal.value} 条，最多加载前 ${SELECT_DATA_PICKER_MAX_RECORDS} 条，建议设置数据过滤缩小范围`
		: ''
)

watch(searchKeyword, () => {
	page.value = 1
})

function parseScopeId(raw) {
	const n = Number(raw)
	return Number.isFinite(n) && n > 0 ? n : null
}

function resolveScope() {
	const system_id = settings.value.sourceSystemId ?? parseScopeId(props.systemId)
	const column_id = settings.value.sourceColumnId ?? parseScopeId(props.columnId)
	if (!system_id || !column_id) {
		throw new Error('缺少数据源栏目信息，请先在设计器中配置数据源')
	}
	return { system_id, column_id }
}

async function mapWithConcurrency(items, limit, task) {
	const out = []
	let cursor = 0
	async function runNext() {
		const index = cursor
		if (index >= items.length) return
		cursor += 1
		out[index] = await task(items[index])
		await runNext()
	}
	await Promise.all(Array.from({ length: Math.min(limit, items.length) }, () => runNext()))
	return out
}

async function loadDisplayFields() {
	const { sourceSystemId, sourceColumnId, sourceDefinitionId: defFromSettings } = settings.value
	let query = null
	if (sourceSystemId && sourceColumnId) {
		query = { systemId: sourceSystemId, columnId: sourceColumnId }
	} else if (defFromSettings) {
		query = { definitionId: defFromSettings, systemId: parseScopeId(props.systemId) || undefined }
	}
	if (!query) throw new Error('请先在设计器中配置数据源表单')

	const res = await fetchFormDesignerDisplayFields(query)
	displayFieldItems.value = res.items || []
	sourceDefinitionId.value = res.definition_id ?? defFromSettings ?? null
}

async function loadRecords() {
	const definitionId = sourceDefinitionId.value
	if (!definitionId || !flatColumns.value.length) {
		loadedRecords.value = []
		sourceTotal.value = 0
		return
	}

	tableLoading.value = true
	try {
		const scope = resolveScope()
		const res = await fetchFormInstanceList({
			systemId: scope.system_id,
			columnId: scope.column_id,
			definitionId,
			page: 1,
			per_page: SELECT_DATA_PICKER_MAX_RECORDS
		})
		sourceTotal.value = res.pagination?.total ?? (res.items || []).length
		const needsSubform = pickerNeedsSubformDetail(pickerTableGroups.value)
		const { byId, byPath } = fieldIndexes.value

		const detailList = await mapWithConcurrency(
			res.items || [],
			DETAIL_FETCH_CONCURRENCY,
			async (item) => {
				if (needsSubform) {
					try {
						return await fetchFormInstanceDetail({
							systemId: scope.system_id,
							columnId: scope.column_id,
							definitionId,
							mongoInstanceId: item.mongo_instance_id
						})
					} catch {
						return itemToDetailShape(item)
					}
				}
				return itemToDetailShape(item)
			}
		)

		loadedRecords.value = detailList
			.filter((detail) =>
				instanceMatchesSelectDataFilters({
					detail,
					filters: settings.value.filters,
					matchMode: settings.value.filterMatchMode,
					fieldById: byId,
					fieldByPath: byPath,
					currentFormModel: props.formModel,
					dialogFieldBySchemaId: dialogFieldBySchemaId.value
				})
			)
			.map((detail) => ({
				mongoInstanceId: detail.mongo_instance_id,
				detail
			}))
	} catch (e) {
		loadedRecords.value = []
		sourceTotal.value = 0
		loadError.value = e?.message || '加载可选数据失败'
	} finally {
		tableLoading.value = false
	}
}

async function bootstrapPicker() {
	loading.value = true
	loadError.value = ''
	searchKeyword.value = ''
	page.value = 1
	selectedSingleId.value = ''
	try {
		if (!settings.value.selectedDisplayFields.length) {
			displayFieldItems.value = []
			loadedRecords.value = []
			loadError.value = '请先在设计器中配置「数据选择过程」的显示字段'
			return
		}
		await loadDisplayFields()
		await loadRecords()
	} catch (e) {
		loadError.value = e?.message || '初始化选择数据失败'
	} finally {
		loading.value = false
	}
}

function selectRecord(mongoInstanceId) {
	selectedSingleId.value = mongoInstanceId
}

function prevPage() {
	if (page.value <= 1) return
	page.value -= 1
}

function nextPage() {
	if (page.value >= totalPages.value) return
	page.value += 1
}

function onCancel() {
	emit('cancel')
}

function onConfirm() {
	const selectedDetails = matchedRecords.value
		.filter((row) => row.mongoInstanceId === selectedSingleId.value)
		.map((row) => row.detail)

	if (!selectedDetails.length) {
		uni.showToast({ title: '请选择一条数据', icon: 'none' })
		return
	}

	const { byPath } = fieldIndexes.value
	const formDisplayPaths =
		settings.value.formDisplayFields.length > 0
			? settings.value.formDisplayFields
			: settings.value.selectedDisplayFields

	const fillUpdates = applySelectDataFillRulesFromDetails({
		details: selectedDetails,
		mappingRulesRaw: settings.value.mappingRules,
		fieldById: fieldIndexes.value.byId,
		fieldByPath: byPath,
		dialogFields: props.fields,
		ownerSubformKey: props.ownerSubformKey || null
	})

	emit('confirm', {
		storedValue: buildSelectDataStoredValue(selectedDetails[0], formDisplayPaths, byPath),
		fillUpdates
	})
}

onMounted(() => {
	bootstrapPicker()
})
</script>

<style scoped lang="scss">
.sdp-page {
	height: 100%;
	display: flex;
	flex-direction: column;
	background: #f7f8fa;
	box-sizing: border-box;
}

.sdp-page__main {
	flex: 1;
	min-height: 0;
	display: flex;
	flex-direction: column;
	box-sizing: border-box;
}

.sdp-page__search {
	flex-shrink: 0;
	padding: 16rpx 24rpx;
	background: #fff;
	box-sizing: border-box;
}

.sdp-page__search-input {
	width: 100%;
	height: 72rpx;
	padding: 0 24rpx;
	font-size: 28rpx;
	background: #f7f8fa;
	border-radius: 36rpx;
	box-sizing: border-box;
}

.sdp-page__hint {
	flex-shrink: 0;
	padding: 8rpx 24rpx 0;
	font-size: 24rpx;
	color: #969799;
}

.sdp-page__hint--warn {
	color: #ed6a0c;
}

.sdp-page__state {
	padding: 48rpx 24rpx;
	text-align: center;
	font-size: 28rpx;
	color: #969799;
}

.sdp-page__list {
	flex: 1;
	min-height: 0;
	padding: 16rpx 24rpx;
	box-sizing: border-box;
}

.sdp-page__table-scroll {
	width: 100%;
}

.sdp-page__table {
	min-width: 100%;
	border: 1rpx solid #ebedf0;
	border-radius: 8rpx;
	overflow: hidden;
	background: #fff;
}

.sdp-page__tr {
	display: flex;
	flex-direction: row;
	border-bottom: 1rpx solid #ebedf0;
}

.sdp-page__tr--head,
.sdp-page__head-group .sdp-page__tr:first-child {
	background: #f7f8fa;
}

.sdp-page__body-row {
	background: #fff;
}

.sdp-page__body-row--selected {
	background: #f0f7ff;
}

.sdp-page__body-row--sub {
	border-top-style: dashed;
}

.sdp-page__th,
.sdp-page__td {
	min-width: 140rpx;
	padding: 12rpx 16rpx;
	font-size: 24rpx;
	line-height: 1.4;
	border-right: 1rpx solid #ebedf0;
	box-sizing: border-box;
	word-break: break-word;
}

.sdp-page__th {
	color: #646566;
	font-weight: 600;
}

.sdp-page__th--select,
.sdp-page__td--select {
	min-width: 72rpx;
	max-width: 72rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}

.sdp-page__th--ghost {
	opacity: 0;
}

.sdp-page__th--group {
	text-align: center;
}

.sdp-page__td {
	color: #323233;
}

.sdp-page__radio {
	width: 32rpx;
	height: 32rpx;
	border: 2rpx solid #c8c9cc;
	border-radius: 50%;
	box-sizing: border-box;
}

.sdp-page__radio--checked {
	border-color: #1989fa;
	background: radial-gradient(circle, #1989fa 0, #1989fa 45%, transparent 50%);
}

.sdp-page__empty {
	padding: 48rpx 16rpx;
	text-align: center;
	color: #969799;
	font-size: 26rpx;
}

.sdp-page__pager {
	flex-shrink: 0;
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 24rpx;
	padding: 16rpx 24rpx 24rpx;
	background: #fff;
	border-top: 1rpx solid #ebedf0;
}

.sdp-page__pager-btn {
	font-size: 28rpx;
	color: #1989fa;
}

.sdp-page__pager-btn--disabled {
	color: #c8c9cc;
}

.sdp-page__pager-info {
	font-size: 26rpx;
	color: #646566;
}
</style>
