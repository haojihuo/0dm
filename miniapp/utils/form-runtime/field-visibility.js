import { RUNTIME_V2_TYPES, SKIP_PAYLOAD_TYPES } from './constants.js'
import { flattenRuntimeFields, forEachRuntimeFieldSlot } from './schema/runtime-field-tree.js'

export function isFieldVisible(field) {
	return field?.visible !== false
}

export function isFieldReadonly(field) {
	return field?.readonly === true
}

export function hasFormulaText(field) {
	const formulaText = String(field?.specialSettings?.formulaText || '').trim()
	return !!formulaText
}

export function hasDefaultFormulaText(field) {
	const defaultFormulaText = String(field?.specialSettings?.defaultFormulaText || '').trim()
	return !!defaultFormulaText
}

/** @deprecated 请使用 hasFormulaText / hasDefaultFormulaText */
export function hasFormulaField(field) {
	return hasFormulaText(field) || hasDefaultFormulaText(field)
}

export function resolveRuntimeFieldReadonly(field) {
	return isFieldReadonly(field) || hasFormulaText(field)
}

export function shouldSkipRootPayloadField(field) {
	if (!field) return true
	if (SKIP_PAYLOAD_TYPES.has(field.type)) return true
	if (field.type === 'divider') return true
	if (isFieldReadonly(field)) return true
	if (hasFormulaText(field)) return true
	return false
}

export function shouldSkipSubformPayload(field) {
	return field?.type === 'subform' && isFieldReadonly(field)
}

export function getVisibleFields(fields) {
	return (fields || []).filter(isFieldVisible)
}

export function getPreviewRelationRuleVisible(field, rootFields, formData) {
	const cfg = field?.relationConfig
	if (!cfg?.enabled) return true

	const sourceField = (rootFields || []).find((item) => item.id === cfg.sourceFieldId)
	if (!sourceField) return false

	const sourceValue = formData?.[cfg.sourceFieldId]
	return String(sourceValue ?? '') === cfg.value
}

export function getPreviewFieldShellVisible(field, rootFields, formData) {
	if (!isFieldVisible(field)) return false
	return getPreviewRelationRuleVisible(field, rootFields, formData)
}

export function getShellVisibleFields(fields, formData, allFields) {
	const lookup = allFields || fields
	return (fields || []).filter((field) => getPreviewFieldShellVisible(field, lookup, formData))
}

function walkRuntimeTreeNodes(nodes, visitor) {
	for (const node of nodes || []) {
		visitor(node)
		if (node.type === 'tabs') {
			for (const pane of Object.values(node.tabsPaneFieldsByTabId || {})) {
				walkRuntimeTreeNodes(pane, visitor)
			}
		} else if (node.type === 'subform') {
			walkRuntimeTreeNodes(node.subformColumnFields || [], visitor)
		}
	}
}

export function collectRelationHiddenFieldIds(tree, formData, allFields) {
	const lookup = allFields || flattenRuntimeFields(tree)
	const hidden = []
	forEachRuntimeFieldSlot(tree, formData, lookup, ({ field, valueFormData }) => {
		if (!getPreviewFieldShellVisible(field, lookup, formData)) {
			hidden.push({ id: field.id, rowFormData: valueFormData !== formData ? valueFormData : null })
		}
	})
	return hidden
}

export function pruneHiddenRelationValues(tree, formData, mode = 'create', allFields) {
	if (mode !== 'create' && mode !== 'edit') return
	const lookup = allFields || flattenRuntimeFields(tree)
	collectRelationHiddenFieldIds(tree, formData, lookup).forEach(({ id, rowFormData }) => {
		if (rowFormData) {
			delete rowFormData[id]
		} else {
			delete formData[id]
		}
	})
}

export function shouldSkipRequiredValidation(field, fields, formData) {
	if (!isFieldVisible(field)) return true
	return !getPreviewFieldShellVisible(field, fields, formData)
}

export function canUseRuntimeWidget(tree) {
	const list = tree || []
	if (!list.length) return false
	let supported = true
	walkRuntimeTreeNodes(list, (node) => {
		if (node.type === 'tabs' || node.type === 'subform') {
			if (!RUNTIME_V2_TYPES.has(node.type)) supported = false
			return
		}
		if (node.subformCellUnsupported) return
		if (!RUNTIME_V2_TYPES.has(node.type)) supported = false
	})
	return supported
}
