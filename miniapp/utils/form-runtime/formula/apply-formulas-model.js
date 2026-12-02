import { buildLabelToModelKeyMap, evaluateFormula } from './formula-evaluator.js'
import { isFormulaField } from './formula-field.js'

const MAX_PASSES = 8

function sameModelCell(a, b) {
	if (Object.is(a, b)) return true
	if ((a === '' || a === null || a === undefined) && (b === '' || b === null || b === undefined)) {
		return true
	}
	if (typeof a === 'number' && typeof b === 'number' && Number.isFinite(a) && Number.isFinite(b)) {
		return a === b
	}
	if (typeof a === 'string' && typeof b === 'string') {
		return a === b
	}
	return false
}

function normalizeComputedValue(field, value, numberEmptyValue) {
	if (value === null) {
		return String(field.type || '') === 'number' ? numberEmptyValue : ''
	}
	if (String(field.type || '') === 'number') {
		if (typeof value === 'number') return value
		const n = Number(value)
		return Number.isFinite(n) ? n : numberEmptyValue
	}
	return typeof value === 'string' ? value : String(value)
}

function collectFormulaRoundPatches(fields, working, numberEmptyValue) {
	const round = {}
	for (const field of fields) {
		const formulaText = isFormulaField(field.specialSettings)
			? String(field.specialSettings?.formulaText ?? '').trim()
			: ''
		if (!formulaText) continue
		const labelMap = buildLabelToModelKeyMap(fields, { excludeKey: field.key })
		const res = evaluateFormula(formulaText, working, labelMap)
		if (res.ok) {
			const nextVal = normalizeComputedValue(field, res.value, numberEmptyValue)
			const cur = working[field.key]
			if (!sameModelCell(cur, nextVal)) {
				round[field.key] = nextVal
			}
		} else if (typeof console !== 'undefined') {
			console.warn('[formula-runtime]', field.key, res.error || 'EVAL_FAILED')
		}
	}
	return round
}

/** 对同一平面字段列表计算 formulaText 应有值，返回需 merge 到 model 的补丁 */
export function computeFormulaUpdatesForFlatModel(model, fields, options = {}) {
	const numberEmptyValue = options.numberEmptyValue ?? ''
	const working = { ...model }
	const finalPatch = {}
	let stopPasses = false
	for (let pass = 0; pass < MAX_PASSES && !stopPasses; pass += 1) {
		const round = collectFormulaRoundPatches(fields, working, numberEmptyValue)
		if (!Object.keys(round).length) {
			stopPasses = true
		} else {
			Object.assign(working, round)
			Object.assign(finalPatch, round)
		}
	}
	return finalPatch
}
