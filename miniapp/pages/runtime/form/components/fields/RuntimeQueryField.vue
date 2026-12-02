<template>
	<view class="query-field" :class="{ 'query-field--loading': loading }">
		<view v-if="!pickerTableGroups.length" class="query-field__empty">请先配置显示字段</view>

		<template v-else-if="!settings.allowMultiple">
			<view class="query-field__single">
				<view
					v-for="(group, gi) in pickerTableGroups"
					:key="`single-${gi}`"
					class="query-field__row"
					:class="{ 'query-field__row--table': group.kind === 'subform' }"
				>
					<text class="query-field__label">{{ group.kind === 'root' ? group.column.label : group.label }}</text>
					<view v-if="group.kind === 'root'" class="query-field__value">
						{{ singleRecord ? cellTextFromDetail(singleRecord, group.column.key) : emptyText }}
					</view>
					<scroll-view v-else scroll-x class="query-field__table-scroll">
						<view class="query-field__mini-table">
							<view class="query-field__mini-table-head">
								<text
									v-for="col in group.columns"
									:key="col.key"
									class="query-field__mini-table-th"
								>{{ col.label }}</text>
							</view>
							<view
								v-for="(row, ri) in buildSingleSubformRows(group)"
								:key="ri"
								class="query-field__mini-table-tr"
							>
								<text
									v-for="col in group.columns"
									:key="col.key"
									class="query-field__mini-table-td"
								>{{ row[col.key] || emptyText }}</text>
							</view>
						</view>
					</scroll-view>
				</view>
			</view>
		</template>

		<scroll-view v-else scroll-x class="query-field__table-scroll">
			<view class="query-field__table">
				<view v-if="hasGroupedHeader" class="query-field__table-head-group">
					<view class="query-field__table-tr">
						<template v-for="(group, gi) in pickerTableGroups" :key="`g-${gi}`">
							<text
								v-if="group.kind === 'root'"
								class="query-field__table-th query-field__table-th--root"
							>{{ group.column.label }}</text>
							<text
								v-else
								class="query-field__table-th query-field__table-th--group"
								:style="{ minWidth: `${group.columns.length * 120}rpx` }"
							>{{ group.label }}</text>
						</template>
					</view>
					<view class="query-field__table-tr">
						<template v-for="(group, gi) in pickerTableGroups" :key="`sg-${gi}`">
							<text
								v-for="col in (group.kind === 'subform' ? group.columns : [])"
								:key="col.key"
								class="query-field__table-th query-field__table-th--sub"
							>{{ col.label }}</text>
						</template>
					</view>
				</view>
				<view v-else class="query-field__table-tr query-field__table-tr--head">
					<text v-for="col in flatColumns" :key="col.key" class="query-field__table-th">{{ col.label }}</text>
				</view>

				<template v-if="displayLines.length">
					<view
						v-for="(line, idx) in displayLines"
						:key="`${line.mongoInstanceId}-${idx}`"
						class="query-field__table-tr"
					>
						<template v-for="(group, gi) in pickerTableGroups" :key="`row-g-${gi}`">
							<template v-if="group.kind === 'root'">
								<text
									class="query-field__table-td"
									:class="{
										'query-field__table-td--root-span': hasSubformBodyRows && line.isFirstLine,
										'query-field__table-td--root-spacer': hasSubformBodyRows && !line.isFirstLine
									}"
								>{{ rootCellText(line, group) }}</text>
							</template>
							<template v-else>
								<text
									v-for="col in group.columns"
									:key="col.key"
									class="query-field__table-td"
								>{{ line.subformCells[col.key] || emptyText }}</text>
							</template>
						</template>
					</view>
				</template>
				<view v-else class="query-field__empty query-field__table-empty">
					{{ loading ? '加载中…' : emptyText }}
				</view>
			</view>
		</scroll-view>
	</view>
</template>

<script setup>
import { computed, inject, ref, watch } from 'vue'
import {
	fetchFormDesignerDisplayFields,
	fetchFormInstanceDetail,
	fetchFormInstanceList
} from '@/api/form.js'
import {
	buildDialogFieldBySchemaId,
	buildPickerTableGroups,
	buildPickerTableGroupsFromDisplayPaths,
	expandPickerRecordsToDisplayLines,
	extractFieldValueFromDetail,
	flattenPickerTableColumns,
	formatSelectDataCellValue,
	indexDisplayFieldItems,
	instanceMatchesSelectDataFilters,
	itemToDetailShape,
	pickerNeedsSubformDetail,
	pickerTableHasSubformRows,
	readSelectDataSpecialSettings,
	sortQueryInstanceDetails
} from '@/utils/form-runtime/select-data/select-data-runtime-utils.js'

const props = defineProps({
	field: { type: Object, required: true },
	formData: { type: Object, default: () => ({}) },
	fields: { type: Array, default: () => [] }
})

const runtimeScope = inject('runtimeUploadScope', () => ({ systemId: '', columnId: '' }))

const emptyText = '暂无内容'
const loading = ref(false)
const displayFieldItems = ref([])
const sourceDefinitionId = ref(null)
const resolvedSourceScope = ref({
	systemId: null,
	columnId: null,
	definitionId: null
})
const queryRecords = ref([])
let loadSeq = 0
let loadTimer = null

const settings = computed(() => readSelectDataSpecialSettings(props.field?.specialSettings))

/** 过滤条件若引用当前表单字段，只监听这些字段，避免 deep watch 整表 formData */
const filterFormSnapshot = computed(() => {
	const snap = {}
	for (const filter of settings.value.filters) {
		if (filter.valueType !== 'form_field' || !filter.targetFieldId) continue
		const target = props.fields.find(
			(f) =>
				f.id === filter.targetFieldId ||
				f.code === filter.targetFieldId ||
				f.schemaFieldId === filter.targetFieldId
		)
		const key = target?.id || filter.targetFieldId
		snap[key] = props.formData[key]
	}
	return JSON.stringify(snap)
})

const currentSystemId = computed(() => {
	const scope = typeof runtimeScope === 'function' ? runtimeScope() : runtimeScope
	const n = Number(scope?.systemId ?? settings.value.sourceSystemId)
	return Number.isFinite(n) && n > 0 ? n : null
})

const currentColumnId = computed(() => {
	const scope = typeof runtimeScope === 'function' ? runtimeScope() : runtimeScope
	const n = Number(scope?.columnId ?? settings.value.sourceColumnId)
	return Number.isFinite(n) && n > 0 ? n : null
})

const pickerTableGroups = computed(() => {
	const paths = settings.value.selectedDisplayFields
	const fromApi = buildPickerTableGroups(displayFieldItems.value, paths)
	if (fromApi.length) return fromApi
	return buildPickerTableGroupsFromDisplayPaths(paths)
})

const flatColumns = computed(() => flattenPickerTableColumns(pickerTableGroups.value))
const hasGroupedHeader = computed(() => pickerTableGroups.value.some((g) => g.kind === 'subform'))
const hasSubformBodyRows = computed(() => pickerTableHasSubformRows(pickerTableGroups.value))
const fieldIndexes = computed(() => indexDisplayFieldItems(displayFieldItems.value))

const dialogFieldBySchemaId = computed(() => buildDialogFieldBySchemaId(props.fields))

function rootCellText(line, group) {
	if (hasSubformBodyRows.value && !line.isFirstLine) return ''
	return line.rootCells[group.column.key] || emptyText
}

const displayLines = computed(() =>
	expandPickerRecordsToDisplayLines(
		queryRecords.value.map((detail) => ({
			mongoInstanceId: detail.mongo_instance_id,
			detail
		})),
		pickerTableGroups.value
	)
)

const singleRecord = computed(() => queryRecords.value[0] ?? null)

function readSubformLineCell(line, col) {
	if (!line) return ''
	const code = String(col.fieldItem?.code ?? '').trim()
	if (!code) return ''
	return formatSelectDataCellValue(line[code])
}

function buildSingleSubformRows(group) {
	const emptyRow = Object.fromEntries(group.columns.map((col) => [col.key, emptyText]))
	if (!singleRecord.value) return [emptyRow]
	const lines = singleRecord.value.subform_values?.[group.subformFieldId] || []
	if (!lines.length) return [emptyRow]
	return lines.map((line) => {
		const row = {}
		for (const col of group.columns) {
			row[col.key] = readSubformLineCell(line, col) || emptyText
		}
		return row
	})
}

function cellTextFromDetail(detail, displayPath) {
	const item = fieldIndexes.value.byPath.get(displayPath)
	if (!item) return emptyText
	const text = formatSelectDataCellValue(extractFieldValueFromDetail(detail, item))
	return text || emptyText
}

function resolveScope() {
	const system_id = settings.value.sourceSystemId ?? resolvedSourceScope.value.systemId ?? currentSystemId.value
	const column_id = settings.value.sourceColumnId ?? resolvedSourceScope.value.columnId ?? currentColumnId.value
	if (!system_id || !column_id) return null
	return { system_id, column_id }
}

async function loadDisplayFields() {
	const { sourceSystemId, sourceColumnId, sourceDefinitionId: defFromSettings } = settings.value
	const headerSystemId = sourceSystemId ?? currentSystemId.value ?? null
	let query = null
	if (sourceSystemId && sourceColumnId) {
		query = { systemId: sourceSystemId, columnId: sourceColumnId }
	} else if (defFromSettings) {
		query = { definitionId: defFromSettings, systemId: headerSystemId || undefined }
	}
	if (!query) {
		displayFieldItems.value = []
		sourceDefinitionId.value = null
		resolvedSourceScope.value = { systemId: null, columnId: null, definitionId: null }
		return false
	}
	try {
		const res = await fetchFormDesignerDisplayFields(query)
		displayFieldItems.value = res.items || []
		const definitionId = res.definition_id ?? defFromSettings ?? null
		sourceDefinitionId.value = definitionId
		resolvedSourceScope.value = {
			systemId: res.system_id ?? sourceSystemId ?? currentSystemId.value ?? null,
			columnId: res.column_id ?? sourceColumnId ?? currentColumnId.value ?? null,
			definitionId
		}
		return Boolean(definitionId)
	} catch {
		displayFieldItems.value = []
		sourceDefinitionId.value = null
		resolvedSourceScope.value = { systemId: null, columnId: null, definitionId: null }
		return false
	}
}

async function loadQueryData() {
	const seq = ++loadSeq
	if (!settings.value.selectedDisplayFields.length) {
		queryRecords.value = []
		return
	}
	loading.value = true
	try {
		const hasSourceMeta = await loadDisplayFields()
		const definitionId =
			resolvedSourceScope.value.definitionId ??
			sourceDefinitionId.value ??
			settings.value.sourceDefinitionId
		if (!hasSourceMeta || !definitionId) {
			queryRecords.value = []
			return
		}
		const requestScope = resolveScope()
		if (!requestScope) {
			queryRecords.value = []
			return
		}
		const res = await fetchFormInstanceList({
			systemId: requestScope.system_id,
			columnId: requestScope.column_id,
			definitionId,
			page: 1,
			per_page: settings.value.allowMultiple ? 100 : 50
		})
		const needsSubform = pickerNeedsSubformDetail(pickerTableGroups.value)
		const { byId, byPath } = fieldIndexes.value
		let details = await Promise.all(
			(res.items || []).map(async (item) => {
				if (needsSubform) {
					try {
						return await fetchFormInstanceDetail({
							systemId: requestScope.system_id,
							columnId: requestScope.column_id,
							definitionId,
							mongoInstanceId: item.mongo_instance_id
						})
					} catch {
						return itemToDetailShape(item)
					}
				}
				return itemToDetailShape(item)
			})
		)
		details = details.filter((detail) =>
			instanceMatchesSelectDataFilters({
				detail,
				filters: settings.value.filters,
				matchMode: settings.value.filterMatchMode,
				fieldById: byId,
				fieldByPath: byPath,
				currentFormModel: props.formData,
				dialogFieldBySchemaId: dialogFieldBySchemaId.value
			})
		)
		if (settings.value.allowMultiple && settings.value.sortField) {
			details = sortQueryInstanceDetails(details, settings.value.sortField, byPath)
		}
		if (seq !== loadSeq) return
		queryRecords.value = settings.value.allowMultiple ? details : details.slice(0, 1)
	} catch {
		if (seq !== loadSeq) return
		queryRecords.value = []
	} finally {
		if (seq === loadSeq) loading.value = false
	}
}

function scheduleLoadQueryData() {
	clearTimeout(loadTimer)
	loadTimer = setTimeout(() => {
		loadQueryData().catch(() => {})
	}, 50)
}

watch(
	() => [
		props.field?.specialSettings,
		filterFormSnapshot.value,
		currentSystemId.value,
		currentColumnId.value
	],
	scheduleLoadQueryData,
	{ immediate: true }
)
</script>

<style scoped lang="scss">
.query-field {
	width: 100%;
	margin-bottom: 32rpx;
	box-sizing: border-box;
}

.query-field:last-child {
	margin-bottom: 0;
}

.query-field__empty {
	font-size: 26rpx;
	color: #969799;
	line-height: 1.5;
	padding: 8rpx 0;
}

.query-field__single {
	display: flex;
	flex-direction: column;
	gap: 16rpx;
}

.query-field__row {
	display: flex;
	flex-direction: row;
	align-items: flex-start;
	gap: 24rpx;
}

.query-field__row--table {
	flex-direction: column;
	gap: 12rpx;
}

.query-field__label {
	flex: 0 0 34%;
	max-width: 34%;
	font-size: 26rpx;
	color: #646566;
	line-height: 1.4;
}

.query-field__row--table .query-field__label {
	flex: none;
	max-width: none;
}

.query-field__value {
	flex: 1;
	min-width: 0;
	font-size: 28rpx;
	color: #323233;
	line-height: 1.5;
	word-break: break-word;
}

.query-field__table-scroll {
	width: 100%;
}

.query-field__mini-table {
	min-width: 100%;
	border: 1rpx solid #ebedf0;
	border-radius: 8rpx;
	overflow: hidden;
}

.query-field__mini-table-head,
.query-field__mini-table-tr {
	display: flex;
	flex-direction: row;
}

.query-field__mini-table-head {
	background: #f7f8fa;
}

.query-field__mini-table-th,
.query-field__mini-table-td {
	flex: 1;
	min-width: 140rpx;
	padding: 12rpx 16rpx;
	font-size: 24rpx;
	line-height: 1.4;
	border-right: 1rpx solid #ebedf0;
	border-bottom: 1rpx solid #ebedf0;
	box-sizing: border-box;
}

.query-field__mini-table-th {
	color: #646566;
	font-weight: 600;
}

.query-field__mini-table-td {
	color: #323233;
	word-break: break-word;
}

.query-field__table {
	min-width: 100%;
	border: 1rpx solid #ebedf0;
	border-radius: 8rpx;
	overflow: hidden;
}

.query-field__table-tr {
	display: flex;
	flex-direction: row;
	border-bottom: 1rpx solid #ebedf0;
}

.query-field__table-tr--head,
.query-field__table-head-group .query-field__table-tr:first-child {
	background: #f7f8fa;
}

.query-field__table-th,
.query-field__table-td {
	min-width: 160rpx;
	padding: 12rpx 16rpx;
	font-size: 24rpx;
	line-height: 1.4;
	border-right: 1rpx solid #ebedf0;
	box-sizing: border-box;
	word-break: break-word;
}

.query-field__table-th {
	color: #646566;
	font-weight: 600;
}

.query-field__table-td {
	color: #323233;
}

.query-field__table-td--root-span {
	align-self: stretch;
}

.query-field__table-td--root-spacer {
	min-height: 0;
	padding-top: 12rpx;
	padding-bottom: 12rpx;
}

.query-field__table-empty {
	padding: 16rpx;
	border-bottom: none;
}
</style>
