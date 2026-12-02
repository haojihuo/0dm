import {
	normalizeFileSubmitValue,
	isEmptyFileList,
	isUploadFieldType,
	parseFileListValue
} from '../field/upload-field.js'
import { isRichTextSemanticallyEmpty } from '../field/rich-text-field.js'
import {
	coerceSelectDataRecordValue,
	hasSelectDataDisplaySelection
} from './select-data/select-data-display-utils.js'
import { flattenRuntimeFields, forEachRuntimeFieldSlot } from './schema/runtime-field-tree.js'
import {
	createSubformRow,
	getSubformSpecialSettings,
	clampSubformRowCount,
	isSubformCellUnsupported,
	readSubformRows
} from './schema/subform-field.js'
import {
	isDeptFieldType,
	isEmptyOrgValue,
	isMemberFieldType,
	isDeptMultiple,
	isMemberMultiple,
	normalizeDeptSubmitValue,
	normalizeMemberSubmitValue,
	parseDeptValue,
	parseMemberValue
} from '../field/org-field.js'
import { SKIP_VALIDATE_TYPES, SKIP_PAYLOAD_TYPES } from './constants.js'
import {
	isFieldVisible,
	resolveRuntimeFieldReadonly,
	shouldSkipRootPayloadField,
	shouldSkipSubformPayload,
	shouldSkipRequiredValidation
} from './field-visibility.js'
import {
	isChoiceArrayType,
	isChoiceScalarType,
	normalizeMultiSelectValue
} from './field-options.js'
import {
	coerceDateRangeValue,
	normalizeDateRangeValue,
	resolveDateRangeInitialValue,
	resolveDateTimeInitialValue
} from './date-time-field.js'
import { normalizeNumberValue } from './field-number.js'

export function resolveFieldInitialValue(field) {
	if (field.type === 'date_time') return resolveDateTimeInitialValue(field)
	if (field.type === 'date_range') return resolveDateRangeInitialValue(field)

	const ss = field.specialSettings || {}
	const mode = String(ss.defaultMode ?? 'custom')

	if (field.type === 'number') {
		if (mode !== 'linkage' && mode !== 'formula') {
			const custom = ss.defaultValue
			if (custom !== undefined && custom !== null && custom !== '') {
				return normalizeNumberValue(custom)
			}
		}
		return ''
	}

	if (field.type === 'input_text' || field.type === 'textarea') {
		if (mode !== 'linkage' && mode !== 'formula') {
			const custom = ss.defaultValue
			if (custom != null && String(custom).trim() !== '') {
				return String(custom)
			}
		}
		return ''
	}

	if (isChoiceScalarType(field.type)) {
		return ''
	}
	if (isChoiceArrayType(field.type)) {
		return []
	}

	if (isMemberFieldType(field.type)) {
		return isMemberMultiple(field) ? [] : null
	}
	if (isDeptFieldType(field.type)) {
		return isDeptMultiple(field) ? [] : null
	}

	if (field.type === 'rich_text') {
		return ''
	}
	if (isUploadFieldType(field.type)) {
		return []
	}
	if (field.type === 'select_data') {
		return null
	}

	if (field.type === 'subform') {
		const settings = getSubformSpecialSettings(field)
		const columns = field.subformColumnFields || []
		const count = clampSubformRowCount(settings.defaultRows, settings)
		return Array.from({ length: count }, () => createSubformRow(columns, resolveFieldInitialValue))
	}

	return ''
}

function coerceSubformRowsFromRecord(subformField, rawRows) {
	const columns = subformField.subformColumnFields || []
	const settings = getSubformSpecialSettings(subformField)
	if (!Array.isArray(rawRows) || !rawRows.length) {
		const count = clampSubformRowCount(settings.defaultRows, settings)
		return Array.from({ length: count }, () => createSubformRow(columns, resolveFieldInitialValue))
	}
	return rawRows.map((row) => {
		const next = createSubformRow(columns, resolveFieldInitialValue)
		for (const col of columns) {
			if (isSubformCellUnsupported(col)) continue
			const byCode = row?.[col.code]
			const byId = row?.[col.id]
			if (byCode !== undefined) {
				next[col.id] = coerceRecordValue(col, byCode)
			} else if (byId !== undefined) {
				next[col.id] = coerceRecordValue(col, byId)
			}
		}
		return next
	})
}

function coerceRecordValue(field, value) {
	if (field.type === 'date_range') return coerceDateRangeValue(value)
	if (isChoiceArrayType(field.type)) return normalizeMultiSelectValue(value)
	if (isMemberFieldType(field.type)) {
		return parseMemberValue(value, isMemberMultiple(field))
	}
	if (isDeptFieldType(field.type)) {
		return parseDeptValue(value, isDeptMultiple(field))
	}
	if (field.type === 'rich_text') {
		return value == null ? '' : String(value)
	}
	if (field.type === 'serial_number') {
		return value == null ? '' : String(value)
	}
	if (isUploadFieldType(field.type)) {
		return parseFileListValue(value)
	}
	if (field.type === 'select_data') {
		return coerceSelectDataRecordValue(value)
	}
	return value
}

function isEmptyValue(value, field) {
	if (field && (isMemberFieldType(field.type) || isDeptFieldType(field.type))) {
		return isEmptyOrgValue(field, value)
	}
	if (field?.type === 'rich_text') {
		return isRichTextSemanticallyEmpty(value)
	}
	if (field && isUploadFieldType(field.type)) {
		return isEmptyFileList(value)
	}
	if (field?.type === 'select_data') {
		return !hasSelectDataDisplaySelection(value)
	}
	if (value === undefined || value === null) return true
	if (typeof value === 'string') return value.trim() === ''
	if (Array.isArray(value)) return value.length === 0
	return false
}

function normalizeSubmitValue(field, raw) {
	if (field.type === 'input_text' || field.type === 'textarea') {
		return raw == null ? '' : String(raw)
	}
	if (field.type === 'number') {
		return normalizeNumberValue(raw)
	}
	if (field.type === 'date_time') {
		if (raw === null || raw === undefined) return null
		return String(raw)
	}
	if (field.type === 'date_range') {
		return normalizeDateRangeValue(raw)
	}
	if (isChoiceScalarType(field.type)) {
		if (raw === null || raw === undefined) return null
		return String(raw)
	}
	if (isChoiceArrayType(field.type)) {
		return normalizeMultiSelectValue(raw)
	}
	if (isMemberFieldType(field.type)) {
		return normalizeMemberSubmitValue(field, raw)
	}
	if (isDeptFieldType(field.type)) {
		return normalizeDeptSubmitValue(field, raw)
	}
	if (field.type === 'rich_text') {
		return raw == null ? '' : String(raw)
	}
	if (isUploadFieldType(field.type)) {
		return normalizeFileSubmitValue(raw)
	}
	return raw ?? ''
}

function resetRuntimeTreeModel(nodes, formData) {
	for (const field of nodes || []) {
		if (!isFieldVisible(field)) continue
		if (field.type === 'tabs') {
			for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
				resetRuntimeTreeModel(pane, formData)
			}
			continue
		}
		if (field.type === 'subform') {
			formData[field.id] = resolveFieldInitialValue(field)
			continue
		}
		if (SKIP_PAYLOAD_TYPES.has(field.type)) continue
		formData[field.id] = resolveFieldInitialValue(field)
	}
}

export function resetFormModel(tree, formData, allFields) {
	Object.keys(formData).forEach((key) => delete formData[key])
	resetRuntimeTreeModel(tree, formData)
}

function applyRecordToTree(nodes, recordValues, formData) {
	for (const field of nodes || []) {
		if (field.type === 'tabs') {
			for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
				applyRecordToTree(pane, recordValues, formData)
			}
			continue
		}
		if (field.type === 'subform') {
			const raw = recordValues[field.id] ?? recordValues[field.code]
			if (raw !== undefined) {
				formData[field.id] = coerceSubformRowsFromRecord(field, raw)
			}
			continue
		}
		// 流水号提交时不带上，但查看/编辑需回显服务端已生成的编号
		if (field.type === 'serial_number') {
			const byCode = recordValues[field.code]
			const byId = recordValues[field.id]
			if (byCode !== undefined) {
				formData[field.id] = coerceRecordValue(field, byCode)
			} else if (byId !== undefined) {
				formData[field.id] = coerceRecordValue(field, byId)
			}
			continue
		}
		if (SKIP_PAYLOAD_TYPES.has(field.type)) continue
		const byCode = recordValues[field.code]
		const byId = recordValues[field.id]
		if (byCode !== undefined) {
			formData[field.id] = coerceRecordValue(field, byCode)
		} else if (byId !== undefined) {
			formData[field.id] = coerceRecordValue(field, byId)
		}
	}
}

export function applyRecordToModel(tree, recordValues, formData) {
	if (!recordValues || typeof recordValues !== 'object') return
	applyRecordToTree(tree, recordValues, formData)
}

export function validateFormModel(tree, formData, allFields) {
	const lookup = allFields || flattenRuntimeFields(tree)
	let invalid = null
	forEachRuntimeFieldSlot(tree, formData, lookup, ({ field, valueFormData }) => {
		if (invalid) return
		if (shouldSkipRequiredValidation(field, lookup, formData)) return
		if (SKIP_VALIDATE_TYPES.has(field.type)) return
		if (field.subformCellUnsupported) return
		if (resolveRuntimeFieldReadonly(field)) return
		if (!field.required) return
		if (isEmptyValue(valueFormData[field.id], field)) {
			invalid = {
				ok: false,
				message: `请填写${field.label || '必填项'}`
			}
		}
	})
	return invalid || { ok: true, message: '' }
}

function buildSubformSubmitRows(subformField, formData, allFields) {
	const rows = readSubformRows(formData, subformField.id)
	return rows.map((row) => {
		const rowPayload = {}
		for (const col of subformField.subformColumnFields || []) {
			if (col.subformCellUnsupported) continue
			if (shouldSkipRequiredValidation(col, allFields, formData)) continue
			if (SKIP_PAYLOAD_TYPES.has(col.type)) continue
			rowPayload[col.code] = normalizeSubmitValue(col, row[col.id])
		}
		return rowPayload
	})
}

function collectSubmitPayload(tree, formData, allFields) {
	const root_values = {}
	const subform_values = {}
	const lookup = allFields || flattenRuntimeFields(tree)

	function walkNodes(nodes) {
		for (const field of nodes || []) {
			if (field.type === 'tabs') {
				for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
					walkNodes(pane)
				}
				continue
			}
			if (field.type === 'subform') {
				if (shouldSkipSubformPayload(field)) continue
				if (shouldSkipRequiredValidation(field, lookup, formData)) continue
				subform_values[field.id] = buildSubformSubmitRows(field, formData, lookup)
				continue
			}
			if (shouldSkipRequiredValidation(field, lookup, formData)) continue
			if (shouldSkipRootPayloadField(field)) continue
			root_values[field.code] = normalizeSubmitValue(field, formData[field.id])
		}
	}

	walkNodes(tree)
	return { root_values, subform_values }
}

export function buildSubmitPayload(tree, formData, allFields) {
	return collectSubmitPayload(tree, formData, allFields)
}
