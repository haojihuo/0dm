/**
 * 联动默认值 + custom 默认（对齐 PC default-value-runtime-utils.ts）
 */

import {
	fetchFormDesignerDisplayFields,
	fetchFormInstanceDetail,
	fetchFormInstanceList
} from '../../../api/form.js'
import {
	extractFieldValueFromDetail,
	indexDisplayFieldItems,
	instanceMatchesSelectDataFilters,
	itemToDetailShape
} from '../select-data/select-data-runtime-utils.js'
import { parseDefaultLinkageConfig } from './default-value-utils.js'
import {
	coerceDefaultValueByFieldType,
	hasEffectiveModelValueForCustomDefault
} from './default-value-model-utils.js'
import { walkRootAndTabsFields, walkRuntimeTree } from '../schema/runtime-field-walk.js'
import { formatDateTimeNow } from '../date-time.js'

export { coerceDefaultValueByFieldType, hasEffectiveModelValueForCustomDefault }
export { walkRootAndTabsFields, walkRuntimeTree } from '../schema/runtime-field-walk.js'

export const RUNTIME_LINKAGE_DEBOUNCE_MS = 200

function hasNonEmptyCustomDefaultValue(value) {
	if (value === undefined || value === null) return false
	if (typeof value === 'string') return value.trim() !== ''
	if (Array.isArray(value)) return value.length > 0
	return true
}

export function resolveDefaultCurrentTimeFromField(field, now = new Date()) {
	if (field.type !== 'date_time') return undefined
	if (!field.specialSettings?.defaultCurrentTime) return undefined
	const mode = String(field.specialSettings.defaultMode ?? 'none')
	if (mode === 'linkage' || mode === 'formula') return undefined
	return formatDateTimeNow(field.specialSettings?.format, now)
}

function applyCustomDefaultForField(field, model) {
	if (hasEffectiveModelValueForCustomDefault(model[field.id])) return
	const mode = String(field.specialSettings?.defaultMode ?? 'none')
	if (mode === 'custom') {
		const raw = field.specialSettings?.defaultValue
		if (raw !== undefined) {
			const customVal = coerceDefaultValueByFieldType(raw, field.type)
			if (hasNonEmptyCustomDefaultValue(customVal)) {
				model[field.id] = customVal
				return
			}
		}
	}
	const currentTime = resolveDefaultCurrentTimeFromField(field)
	if (currentTime !== undefined) {
		model[field.id] = currentTime
	}
}

export function applyCustomDefaultsToRuntimeModel(tree, model) {
	walkRootAndTabsFields(tree, (field) => {
		applyCustomDefaultForField(field, model)
	})
}

function buildRuntimeLinkageDialogFields(tree) {
	const out = []
	walkRuntimeTree(tree, (field) => {
		if (field.type === 'subform' || field.type === 'divider' || field.type === 'query' || field.type === 'tabs') {
			return
		}
		out.push({
			schemaFieldId: field.id,
			key: field.id,
			type: field.type,
			specialSettings: field.specialSettings
		})
	})
	return out
}

function collectRuntimeLinkageTargetFields(tree, out = []) {
	walkRootAndTabsFields(tree, (field) => {
		if (String(field.specialSettings?.defaultMode ?? '') === 'linkage') {
			out.push(field)
		}
	})
	return out
}

function collectRuntimeSubformLinkageTargets(tree, out = []) {
	for (const field of tree || []) {
		if (field.type === 'subform') {
			const columns = (field.subformColumnFields || []).filter(
				(child) => String(child.specialSettings?.defaultMode ?? '') === 'linkage'
			)
			if (columns.length) out.push({ subform: field, columns })
		} else if (field.type === 'tabs') {
			for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
				collectRuntimeSubformLinkageTargets(pane, out)
			}
		}
	}
	return out
}

function buildDialogFieldBySchemaId(dialogFields) {
	const map = new Map()
	for (const field of dialogFields || []) {
		const schemaId = String(field.schemaFieldId ?? '').trim()
		if (schemaId) map.set(schemaId, field)
	}
	return map
}

function isDefaultLinkageConfiguredSafe(config) {
	if (!config) return false
	if (config.sourceSystemId <= 0 || config.sourceColumnId <= 0) return false
	if (!config.sourceFieldId && !config.sourceDisplayPath) return false
	return true
}

export function createLinkageFetchCache() {
	return {
		displayFields: new Map(),
		instances: new Map(),
		details: new Map()
	}
}

function linkageSourceKey(linkage, definitionId) {
	return `${linkage.sourceSystemId}:${linkage.sourceColumnId}:${definitionId ?? ''}`
}

async function loadLinkageDisplayFields(linkage, cache) {
	if (linkage.sourceSystemId <= 0 || linkage.sourceColumnId <= 0) {
		return { items: [], definitionId: null }
	}
	const key = linkageSourceKey(linkage)
	const cached = cache?.displayFields.get(key)
	if (cached) return cached
	const task = fetchFormDesignerDisplayFields({
		systemId: linkage.sourceSystemId,
		columnId: linkage.sourceColumnId
	}).then((res) => ({
		items: res?.items ?? res?.data?.items ?? [],
		definitionId: Number(res?.definition_id ?? res?.data?.definition_id ?? 0) || null
	}))
	cache?.displayFields.set(key, task)
	return task
}

async function loadLinkageInstanceItems(linkage, definitionId, cache) {
	const key = linkageSourceKey(linkage, definitionId)
	const cached = cache?.instances.get(key)
	if (cached) return cached
	const task = fetchFormInstanceList({
		systemId: linkage.sourceSystemId,
		columnId: linkage.sourceColumnId,
		definitionId,
		page: 1,
		per_page: 100
	}).then((res) => res?.items ?? res?.data?.items ?? [])
	cache?.instances.set(key, task)
	return task
}

function linkageNeedsSubformValues(input) {
	if (input.sourceItem.subform_field_id) return true
	return input.linkage.filters.some((filter) => {
		const item =
			(filter.sourceFieldId ? input.byId.get(filter.sourceFieldId) : undefined) ||
			(filter.sourceDisplayPath ? input.byPath.get(filter.sourceDisplayPath) : undefined)
		return Boolean(item?.subform_field_id)
	})
}

async function fetchLinkageCandidateDetails(input) {
	const resolvedDefId = input.definitionId ?? input.linkage.sourceDefinitionId
	if (!resolvedDefId || resolvedDefId <= 0) return []
	const items = await loadLinkageInstanceItems(input.linkage, resolvedDefId, input.cache)
	if (!input.needsSubformValues) return items.map((item) => itemToDetailShape(item))
	const key = linkageSourceKey(input.linkage, resolvedDefId)
	const cached = input.cache?.details.get(key)
	if (cached) return cached
	const task = Promise.all(
		items.slice(0, 30).map(async (item) => {
			try {
				return await fetchFormInstanceDetail({
					systemId: input.linkage.sourceSystemId,
					columnId: input.linkage.sourceColumnId,
					definitionId: resolvedDefId,
					mongoInstanceId: item.mongo_instance_id
				})
			} catch {
				return itemToDetailShape(item)
			}
		})
	)
	input.cache?.details.set(key, task)
	return task
}

function findMatchingLinkageDetail(details, ctxBase) {
	return details.find((detail) =>
		instanceMatchesSelectDataFilters({
			...ctxBase,
			detail
		})
	)
}

export async function resolveDefaultLinkageValue(input) {
	const linkage = input.linkage ? parseDefaultLinkageConfig(input.linkage) : null
	if (!isDefaultLinkageConfiguredSafe(linkage)) return undefined
	const { items: displayFields, definitionId } = await loadLinkageDisplayFields(
		linkage,
		input.cache
	)
	const { byId, byPath } = indexDisplayFieldItems(displayFields)
	const dialogFieldBySchemaId = buildDialogFieldBySchemaId(input.dialogFields)
	const sourceItem =
		(linkage.sourceFieldId ? byId.get(linkage.sourceFieldId) : undefined) ||
		(linkage.sourceDisplayPath ? byPath.get(linkage.sourceDisplayPath) : undefined)
	if (!sourceItem) return undefined
	const details = await fetchLinkageCandidateDetails({
		linkage,
		definitionId,
		needsSubformValues: linkageNeedsSubformValues({ linkage, sourceItem, byId, byPath }),
		cache: input.cache
	})
	const ctxBase = {
		filters: linkage.filters,
		matchMode: linkage.filterMatchMode,
		fieldById: byId,
		fieldByPath: byPath,
		currentFormModel: input.currentFormModel,
		dialogFieldBySchemaId
	}
	const matched = findMatchingLinkageDetail(details, ctxBase)
	if (!matched) return undefined
	const raw = extractFieldValueFromDetail(matched, sourceItem)
	return coerceDefaultValueByFieldType(raw, input.targetFieldType)
}

function buildSubformRowLinkageModel(model, row) {
	return { ...model, ...row }
}

async function applyDefaultLinkagesToSubformRows(input) {
	const targets = collectRuntimeSubformLinkageTargets(input.fields)
	if (!targets.length) return
	const tasks = []
	const pushRowTasks = (row, columns) => {
		if (!row || typeof row !== 'object') return
		const rowRecord = row
		const rowModel = buildSubformRowLinkageModel(input.model, rowRecord)
		for (const column of columns) {
			tasks.push(
				resolveDefaultLinkageValue({
					linkage: parseDefaultLinkageConfig(column.specialSettings?.defaultLinkage),
					targetFieldType: column.type,
					currentFormModel: rowModel,
					dialogFields: input.dialogFields,
					cache: input.cache
				}).then((value) => {
					if (value !== undefined) rowRecord[column.id] = value
				})
			)
		}
	}
	for (const target of targets) {
		const rows = input.model[target.subform.id]
		if (Array.isArray(rows)) {
			for (const row of rows) pushRowTasks(row, target.columns)
		}
	}
	await Promise.all(tasks)
}

function serializeLinkageDependencyValue(value) {
	if (value === null || value === undefined) return ''
	if (typeof value === 'object') {
		try {
			return JSON.stringify(value)
		} catch {
			return ''
		}
	}
	return String(value)
}

export function buildRuntimeLinkageDependencySignature(tree, model) {
	const parts = []
	const appendPart = ({ field, scopeKey, valueModel }) => {
		const linkage = parseDefaultLinkageConfig(field.specialSettings?.defaultLinkage)
		if (!isDefaultLinkageConfiguredSafe(linkage)) return
		const filterParts = linkage.filters.map((filter) => {
			const target =
				filter.valueType === 'form_field' && filter.targetFieldId
					? serializeLinkageDependencyValue(valueModel[filter.targetFieldId])
					: filter.staticValue
			return [filter.sourceFieldId, filter.sourceDisplayPath, filter.operator, target].join('~')
		})
		parts.push(
			[
				scopeKey,
				field.id,
				linkage.sourceSystemId,
				linkage.sourceColumnId,
				linkage.sourceDefinitionId,
				linkage.sourceFieldId,
				linkage.sourceDisplayPath,
				linkage.filterMatchMode,
				hasEffectiveModelValueForCustomDefault(valueModel[field.id]) ? 'filled' : 'empty',
				filterParts.join('|')
			].join('#')
		)
	}
	for (const field of collectRuntimeLinkageTargetFields(tree)) {
		appendPart({ field, scopeKey: 'root', valueModel: model })
	}
	for (const target of collectRuntimeSubformLinkageTargets(tree)) {
		const rows = model[target.subform.id]
		if (Array.isArray(rows)) {
			rows.forEach((row, rowIndex) => {
				if (row && typeof row === 'object') {
					const rowModel = buildSubformRowLinkageModel(model, row)
					for (const column of target.columns) {
						appendPart({
							field: column,
							scopeKey: `${target.subform.id}[${rowIndex}]`,
							valueModel: rowModel
						})
					}
				}
			})
		}
	}
	return parts.join('\n')
}

export async function applyDefaultLinkagesToRuntimeModel(tree, model) {
	const linkageFields = collectRuntimeLinkageTargetFields(tree)
	const subformTargets = collectRuntimeSubformLinkageTargets(tree)
	if (!linkageFields.length && !subformTargets.length) return
	const dialogFields = buildRuntimeLinkageDialogFields(tree)
	const cache = createLinkageFetchCache()
	await Promise.all([
		...linkageFields.map(async (field) => {
			try {
				const linkage = parseDefaultLinkageConfig(field.specialSettings?.defaultLinkage)
				const value = await resolveDefaultLinkageValue({
					linkage,
					targetFieldType: field.type,
					currentFormModel: model,
					dialogFields,
					cache
				})
				if (value !== undefined) {
					model[field.id] = value
				}
			} catch (error) {
				console.warn('[runtime-form] linkage default failed', field.id, error)
			}
		}),
		applyDefaultLinkagesToSubformRows({ fields: tree, model, dialogFields, cache }).catch((error) => {
			console.warn('[runtime-form] subform linkage default failed', error)
		})
	])
}
