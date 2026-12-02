/**
 * defaultFormulaText 默认值公式（对齐 PC default-value-formula-runtime.ts）
 */

import { evaluateFormula } from './clean-node-preview.js'
import {
	coerceDefaultValueByFieldType,
	hasEffectiveModelValueForCustomDefault
} from '../defaults/default-value-model-utils.js'
import { walkRootAndTabsFields } from '../schema/runtime-field-walk.js'
import { runtimeTreeToSchemaFields } from '../schema/runtime-field-schema-adapter.js'

const FORMULA_FIELD_TYPES = new Set([
	'input_text',
	'textarea',
	'number',
	'radio',
	'checkbox',
	'select',
	'multi_select',
	'date_time'
])

function walkFormulaContextFields(fields, excludeFieldId, out) {
	for (const field of fields || []) {
		if (field.id === excludeFieldId) {
			/* skip self */
		} else if (field.type === 'divider' || field.type === 'query') {
			/* skip */
		} else if (field.type === 'subform' || field.type === 'tabs') {
			if (field.children?.length) walkFormulaContextFields(field.children, excludeFieldId, out)
		} else if (FORMULA_FIELD_TYPES.has(field.type)) {
			out.push(field)
		}
	}
}

export function listDefaultFormulaContextFields(allFields, excludeFieldId) {
	const out = []
	walkFormulaContextFields(allFields, excludeFieldId, out)
	return out
}

function resolveOwnerSubformId(fields, fieldId) {
	for (const field of fields || []) {
		if (field.type === 'subform') {
			if ((field.children ?? []).some((child) => child.id === fieldId)) return field.id
		} else if (field.type === 'tabs' && field.children?.length) {
			const found = resolveOwnerSubformId(field.children, fieldId)
			if (found) return found
		}
	}
	return ''
}

export function listDefaultFormulaCandidateFields(allFields, excludeFieldId) {
	const ownerSubformId = resolveOwnerSubformId(allFields, excludeFieldId)
	const out = []
	const walk = (list, subform) => {
		for (const field of list || []) {
			if (field.id === excludeFieldId || field.type === 'divider' || field.type === 'query') {
				/* skip */
			} else if (field.type === 'subform') {
				if (!ownerSubformId || ownerSubformId === field.id) walk(field.children ?? [], field)
			} else if (field.type === 'tabs') {
				if (field.children?.length) walk(field.children, subform)
			} else if (FORMULA_FIELD_TYPES.has(field.type)) {
				out.push({
					field,
					subformLabel: subform ? String(subform.label || '').trim() : '',
					sameSubform: Boolean(subform && subform.id === ownerSubformId)
				})
			}
		}
	}
	walk(allFields, null)
	return out
}

export function buildSubformColumnRefLabel(subformLabel, columnLabel) {
	const subform = String(subformLabel || '').trim()
	const column = String(columnLabel || '').trim()
	if (!subform || !column) return column
	return `${subform}-${column}`
}

function buildLegacySubformColumnRefLabel(subformLabel, columnLabel) {
	const subform = String(subformLabel || '').trim()
	const column = String(columnLabel || '').trim()
	if (!subform || !column) return column
	return `${subform}.${column}`
}

export function normalizeDefaultFormulaFieldRefs(formulaText) {
	return String(formulaText ?? '').replace(
		/\{([^}\n\r]+)\}/g,
		(_, label) => `[${String(label).trim()}]`
	)
}

export function buildDefaultFormulaEvalRow(input) {
	const row = { ...input.model }
	const ctxFields = listDefaultFormulaContextFields(input.schemaFields, input.excludeFieldId)
	for (const field of ctxFields) {
		const label = String(field.label || field.id).trim()
		if (label) {
			const key = field.id
			const fromModel = input.model[key]
			if (fromModel !== undefined) {
				row[label] = fromModel
				row[key] = fromModel
			}
		}
	}
	for (const dialogField of input.dialogFields || []) {
		const key = String(dialogField.key ?? '')
		const label = String(dialogField.label ?? key).trim()
		if (key && label) {
			const val = input.model[key]
			if (val !== undefined) {
				row[label] = val
				row[key] = val
			}
		}
	}
	return row
}

function normalizeFormulaNumberNoise(value) {
	if (typeof value === 'number' && Number.isFinite(value) && !Number.isInteger(value)) {
		return Number(value.toFixed(10))
	}
	return value
}

const FORMULA_FIELD_REF_PATTERN = /\[([^\]\n\r]+)\]/g
const FORMULA_REF_UNSAFE_CHAR_PATTERN = /[+\-*/,()'"]/

export function maskUnsafeFormulaFieldRefs(formulaText, evalRow) {
	const text = String(formulaText ?? '')
	const tokenByLabel = new Map()
	let seq = 0
	const masked = text.replace(FORMULA_FIELD_REF_PATTERN, (whole, rawLabel) => {
		const label = String(rawLabel).trim()
		if (!label || !FORMULA_REF_UNSAFE_CHAR_PATTERN.test(label)) return whole
		const existing = tokenByLabel.get(label)
		if (existing) return `[${existing}]`
		let token = `__DVFREF${seq}__`
		while (Object.prototype.hasOwnProperty.call(evalRow, token)) {
			seq += 1
			token = `__DVFREF${seq}__`
		}
		seq += 1
		tokenByLabel.set(label, token)
		return `[${token}]`
	})
	if (tokenByLabel.size === 0) return { formulaText: text, evalRow }
	const nextRow = { ...evalRow }
	for (const [label, token] of tokenByLabel) nextRow[token] = evalRow[label]
	return { formulaText: masked, evalRow: nextRow }
}

function evaluateDefaultFormulaWithEvalRow(input) {
	const rawFormula = String(input.formulaText ?? '').trim()
	if (!rawFormula) return undefined
	const masked = maskUnsafeFormulaFieldRefs(
		normalizeDefaultFormulaFieldRefs(rawFormula),
		input.evalRow
	)
	try {
		const result = evaluateFormula(masked.formulaText, masked.evalRow, {
			resultType: input.targetFieldType === 'number' ? 'number' : 'string'
		})
		if (result === null || result === undefined) return undefined
		return coerceDefaultValueByFieldType(
			normalizeFormulaNumberNoise(result),
			input.targetFieldType
		)
	} catch {
		return undefined
	}
}

const SUBFORM_AGGREGATE_CALL_PATTERN = /\b(SUM|AVERAGE|PRODUCT|MAX|MIN|COUNT)\s*\(([^()]*)\)/gi

export function collectSubformColumnValues(fields, model) {
	const columnValues = new Map()
	const register = (key, values) => {
		if (key && !columnValues.has(key)) columnValues.set(key, values)
	}
	const walk = (list) => {
		for (const field of list || []) {
			if (field.type === 'subform') {
				const rawRows = model[field.id]
				const rows = Array.isArray(rawRows) ? rawRows : []
				for (const column of field.children ?? []) {
					const values = rows.map((row) =>
						row && typeof row === 'object' ? row[column.id] : undefined
					)
					const columnLabel = String(column.label || '').trim()
					register(buildSubformColumnRefLabel(field.label, columnLabel), values)
					register(buildLegacySubformColumnRefLabel(field.label, columnLabel), values)
					register(columnLabel, values)
					register(column.id, values)
				}
			} else if (field.type === 'tabs' && field.children?.length) {
				walk(field.children)
			}
		}
	}
	walk(fields)
	return columnValues
}

function isEmptyFormulaOperand(value) {
	if (value === null || value === undefined) return true
	if (Array.isArray(value)) return value.length === 0
	if (typeof value === 'string') return value.trim() === ''
	if (typeof value === 'number') return Number.isNaN(value)
	return false
}

function toFormulaNumericLiterals(values) {
	const literals = []
	for (const value of values) {
		if (!isEmptyFormulaOperand(value)) {
			const num = Number(value)
			if (Number.isFinite(num)) literals.push(String(num))
		}
	}
	return literals
}

export function expandSubformAggregateRefs(input) {
	if (!input.columnValues.size) return input.formulaText
	return input.formulaText.replace(
		SUBFORM_AGGREGATE_CALL_PATTERN,
		(matched, fnName, argText) => {
			const args = []
			let expanded = false
			for (const rawArg of String(argText).split(',')) {
				const arg = rawArg.trim()
				const refLabel = /^\[([^\]]+)\]$/.exec(arg)?.[1]?.trim() ?? ''
				const values = refLabel ? input.columnValues.get(refLabel) : undefined
				if (values && !Object.prototype.hasOwnProperty.call(input.evalRow, refLabel)) {
					args.push(...toFormulaNumericLiterals(values))
					expanded = true
				} else if (arg) {
					args.push(arg)
				}
			}
			return expanded ? `${fnName}(${args.join(',')})` : matched
		}
	)
}

export function resolveDefaultFormulaValue(input) {
	const evalRow = buildDefaultFormulaEvalRow({
		model: input.model,
		dialogFields: input.dialogFields || [],
		schemaFields: input.schemaFields,
		excludeFieldId: input.excludeFieldId
	})
	return evaluateDefaultFormulaWithEvalRow({
		formulaText: expandSubformAggregateRefs({
			formulaText: normalizeDefaultFormulaFieldRefs(String(input.formulaText ?? '')),
			evalRow,
			columnValues: collectSubformColumnValues(input.schemaFields, input.model)
		}),
		targetFieldType: input.targetFieldType,
		evalRow
	})
}

function walkSubformDefaultFormulaTargets(fields, out) {
	for (const field of fields || []) {
		if (field.type === 'subform') {
			const columns = (field.children ?? []).filter(
				(child) =>
					String(child.specialSettings?.defaultMode ?? '') === 'formula'
					&& String(child.specialSettings?.defaultFormulaText ?? '').trim() !== ''
			)
			if (columns.length) out.push({ subform: field, columns })
		} else if (field.type === 'tabs' && field.children?.length) {
			walkSubformDefaultFormulaTargets(field.children, out)
		}
	}
}

export function registerSubformRowColumnValue(input) {
	input.evalRow[input.column.id] = input.value
	const label = String(input.column.label || input.column.id).trim()
	if (!label) return
	input.evalRow[label] = input.value
	const refLabel = buildSubformColumnRefLabel(input.subformLabel, label)
	if (refLabel !== label) input.evalRow[refLabel] = input.value
	const legacyRefLabel = buildLegacySubformColumnRefLabel(input.subformLabel, label)
	if (legacyRefLabel !== label && legacyRefLabel !== refLabel) {
		input.evalRow[legacyRefLabel] = input.value
	}
}

function buildSubformRowFormulaEvalRow(input) {
	const evalRow = { ...input.rootEvalRow }
	for (const column of input.columns) {
		const value = column.id === input.targetColumnId ? undefined : input.row[column.id]
		if (value !== undefined) {
			registerSubformRowColumnValue({
				evalRow,
				column,
				value,
				subformLabel: input.subformLabel
			})
		}
	}
	return evalRow
}

function hasComputableFormulaOperand(formulaText, evalRow) {
	const refs = [...String(formulaText).matchAll(/\[([^\]\n\r]+)\]/g)]
		.map((match) => String(match[1] ?? '').trim())
		.filter(Boolean)
	if (!refs.length) return true
	return refs.some((ref) => !isEmptyFormulaOperand(evalRow[ref]))
}

function applyDefaultFormulasToSubformRow(input) {
	for (const column of input.targetColumns) {
		const shouldSkip =
			!input.recalculate && hasEffectiveModelValueForCustomDefault(input.row[column.id])
		if (!shouldSkip) {
			const formulaText = normalizeDefaultFormulaFieldRefs(
				String(column.specialSettings?.defaultFormulaText ?? '')
			)
			const evalRow = buildSubformRowFormulaEvalRow({
				rootEvalRow: input.rootEvalRow,
				columns: input.columns,
				row: input.row,
				targetColumnId: column.id,
				subformLabel: input.subformLabel
			})
			if (hasComputableFormulaOperand(formulaText, evalRow)) {
				const value = evaluateDefaultFormulaWithEvalRow({
					formulaText,
					targetFieldType: column.type,
					evalRow
				})
				if (value !== undefined) {
					input.row[column.id] = value
				}
			} else if (input.recalculate && !isEmptyFormulaOperand(input.row[column.id])) {
				input.row[column.id] = ''
			}
		}
	}
}

export function applyDefaultFormulasToSubformRows(fields, model, options) {
	const targets = []
	walkSubformDefaultFormulaTargets(fields, targets)
	for (const target of targets) {
		const rows = model[target.subform.id]
		if (Array.isArray(rows)) {
			const columns = target.subform.children ?? []
			const rootEvalRow = buildDefaultFormulaEvalRow({
				model,
				dialogFields: [],
				schemaFields: fields,
				excludeFieldId: target.subform.id
			})
			for (const row of rows) {
				if (row && typeof row === 'object') {
					applyDefaultFormulasToSubformRow({
						row,
						columns,
						targetColumns: target.columns,
						rootEvalRow,
						subformLabel: String(target.subform.label || '').trim(),
						recalculate: Boolean(options?.recalculate)
					})
				}
			}
		}
	}
}

function walkSchemaDefaultFormulaFields(fields, out) {
	for (const field of fields || []) {
		if (field.type === 'divider' || field.type === 'query' || field.type === 'subform') {
			/* skip */
		} else if (field.type === 'tabs') {
			if (field.children?.length) walkSchemaDefaultFormulaFields(field.children, out)
		} else if (String(field.specialSettings?.defaultMode ?? '') === 'formula') {
			out.push(field)
		}
	}
}

export function applyDefaultFormulasToSchemaModel(fields, model) {
	applyDefaultFormulasToSubformRows(fields, model)
	const targets = []
	walkSchemaDefaultFormulaFields(fields, targets)
	for (const field of targets) {
		const formulaText = String(field.specialSettings?.defaultFormulaText ?? '').trim()
		if (formulaText) {
			const value = resolveDefaultFormulaValue({
				formulaText,
				targetFieldType: field.type,
				model,
				dialogFields: [],
				schemaFields: fields,
				excludeFieldId: field.id
			})
			if (value !== undefined) {
				model[field.id] = value
			}
		}
	}
}

function applyDefaultFormulasToRuntimeSchemaModel(fields, model, options = {}) {
	applyDefaultFormulasToSubformRows(fields, model, options)
	const targets = []
	walkSchemaDefaultFormulaFields(fields, targets)
	for (const field of targets) {
		const shouldSkip =
			!options?.recalculate && hasEffectiveModelValueForCustomDefault(model[field.id])
		const formulaText = String(field.specialSettings?.defaultFormulaText ?? '').trim()
		if (!shouldSkip && formulaText) {
			const value = resolveDefaultFormulaValue({
				formulaText,
				targetFieldType: field.type,
				model,
				dialogFields: [],
				schemaFields: fields,
				excludeFieldId: field.id
			})
			if (value !== undefined) {
				model[field.id] = value
			}
		}
	}
	applyDefaultFormulasToSubformRows(fields, model, options)
}

/** Runtime 默认公式：使用 model[field.id]；默认仅对空字段写入 */
export function applyDefaultFormulasToRuntimeModel(tree, model, options = {}) {
	const schemaFields = runtimeTreeToSchemaFields(tree)
	applyDefaultFormulasToRuntimeSchemaModel(schemaFields, model, options)
}

/** 根级 + tabs 内参与 formulaText 求值的平面字段（不含子表列） */
export function collectFlatFormulaContextFields(tree) {
	const out = []
	walkRootAndTabsFields(tree, (field) => {
		out.push({
			key: field.id,
			id: field.id,
			label: field.label || field.title,
			type: field.type,
			specialSettings: field.specialSettings
		})
	})
	return out
}
