/**
 * formulaText 实时公式求值（对齐 PC formula-evaluator.ts）
 * 引用语法：{字段label}；函数：LEN / CONCAT / ROUND / IF
 */

import { parseFormulaDependencyLabels } from './formula-dependencies.js'

export const FORMULA_MVP_FUNCS = new Set(['LEN', 'CONCAT', 'ROUND', 'IF'])

export const FORMULA_DEFAULT_FUNCS = new Set([
	...FORMULA_MVP_FUNCS,
	'SUM',
	'AVERAGE',
	'MIN',
	'MAX',
	'COUNT'
])

const COMPARE_OPS = new Set(['>', '<', '>=', '<=', '==', '!='])

function isEmptyModelValue(v) {
	if (v === null || v === undefined) return true
	if (typeof v === 'string') return v.trim() === ''
	return false
}

function fieldValueToLiteral(value) {
	if (isEmptyModelValue(value)) return null
	if (typeof value === 'number' && Number.isFinite(value)) return String(value)
	if (typeof value === 'boolean') return value ? 'true' : 'false'
	return JSON.stringify(String(value))
}

/** fields: { key, label, id? } */
export function buildLabelToModelKeyMap(fields, opts = {}) {
	const m = new Map()
	for (const f of fields || []) {
		const key = String(f.key ?? f.id ?? '').trim()
		if (!key) continue
		if (opts.excludeKey && key === opts.excludeKey) continue
		const label = String(f.label ?? f.title ?? '').trim()
		if (label && !m.has(label)) {
			m.set(label, key)
		}
	}
	return m
}

function substituteFieldRefs(raw, model, labelToModelKey) {
	let expr = ''
	let i = 0
	while (i < raw.length) {
		const open = raw.indexOf('{', i)
		if (open < 0) {
			expr += raw.slice(i)
			break
		}
		expr += raw.slice(i, open)
		const close = raw.indexOf('}', open + 1)
		if (close < 0) return { ok: false, error: 'UNBALANCED_BRACE' }
		const inner = raw.slice(open + 1, close).trim()
		const key = labelToModelKey.get(inner)
		if (!key) return { ok: false, error: `UNKNOWN_FIELD:${inner}` }
		const literal = fieldValueToLiteral(model[key])
		if (literal === null) return { ok: false, nullResult: true }
		expr += literal
		i = close + 1
	}
	const compact = expr.trim()
	if (!compact) return { ok: false, error: 'EMPTY_EXPR' }
	if (compact.includes('{') || compact.includes('}')) {
		return { ok: false, error: 'RESIDUAL_BRACE' }
	}
	return { ok: true, expr: compact }
}

function tokenizeExpression(expr, allowedFuncs) {
	const tokens = []
	let i = 0
	while (i < expr.length) {
		const ch = expr[i]
		if (/\s/.test(ch)) {
			i += 1
			continue
		}
		if (ch === '(') {
			tokens.push({ type: 'lparen' })
			i += 1
			continue
		}
		if (ch === ')') {
			tokens.push({ type: 'rparen' })
			i += 1
			continue
		}
		if (ch === ',') {
			tokens.push({ type: 'comma' })
			i += 1
			continue
		}
		if (ch === '"') {
			i += 1
			let value = ''
			while (i < expr.length) {
				const cur = expr[i]
				if (cur === '\\' && i + 1 < expr.length) {
					value += expr[i + 1]
					i += 2
					continue
				}
				if (cur === '"') {
					i += 1
					break
				}
				value += cur
				i += 1
			}
			tokens.push({ type: 'string', value })
			continue
		}
		const two = expr.slice(i, i + 2)
		if (COMPARE_OPS.has(two)) {
			tokens.push({ type: 'op', value: two })
			i += 2
			continue
		}
		if ('+-*/><'.includes(ch)) {
			tokens.push({ type: 'op', value: ch })
			i += 1
			continue
		}
		if (/[0-9.]/.test(ch)) {
			let j = i
			while (j < expr.length && /[0-9.]/.test(expr[j])) j += 1
			const num = Number(expr.slice(i, j))
			if (!Number.isFinite(num)) throw new Error('INVALID_NUMBER')
			tokens.push({ type: 'number', value: num })
			i = j
			continue
		}
		if (/[A-Za-z_]/.test(ch)) {
			let j = i
			while (j < expr.length && /[A-Za-z0-9_]/.test(expr[j])) j += 1
			const name = expr.slice(i, j)
			if (!allowedFuncs.has(name)) throw new Error(`UNKNOWN_IDENT:${name}`)
			tokens.push({ type: 'ident', name })
			i = j
			continue
		}
		throw new Error(`UNEXPECTED_CHAR:${ch}`)
	}
	return tokens
}

function asNumber(value) {
	if (typeof value === 'number') {
		if (!Number.isFinite(value)) throw new Error('NOT_A_NUMBER')
		return value
	}
	if (typeof value === 'boolean') return value ? 1 : 0
	const n = Number(value)
	if (!Number.isFinite(n)) throw new Error('NOT_A_NUMBER')
	return n
}

function asBoolean(value) {
	if (typeof value === 'boolean') return value
	if (typeof value === 'number') return value !== 0 && Number.isFinite(value)
	return String(value).length > 0
}

function compareValues(op, left, right) {
	const bothNumbers =
		(typeof left === 'number' || (typeof left === 'string' && left.trim() !== ''))
		&& (typeof right === 'number' || (typeof right === 'string' && right.trim() !== ''))
	if (bothNumbers) {
		const ln = asNumber(left)
		const rn = asNumber(right)
		switch (op) {
			case '>': return ln > rn
			case '<': return ln < rn
			case '>=': return ln >= rn
			case '<=': return ln <= rn
			case '==': return ln === rn
			case '!=': return ln !== rn
			default: throw new Error('INVALID_COMPARE_OP')
		}
	}
	const ls = String(left)
	const rs = String(right)
	switch (op) {
		case '==': return ls === rs
		case '!=': return ls !== rs
		default: throw new Error('INVALID_COMPARE_TYPE')
	}
}

function roundValue(value, digits) {
	const d = Math.max(0, Math.min(20, Math.trunc(asNumber(digits))))
	const factor = 10 ** d
	return Math.round(value * factor) / factor
}

function callFormulaFunction(name, args) {
	switch (name) {
		case 'LEN':
			if (args.length !== 1) throw new Error('LEN_ARG_COUNT')
			return String(args[0]).length
		case 'CONCAT':
			return args.map((item) => String(item)).join('')
		case 'ROUND':
			if (args.length !== 2) throw new Error('ROUND_ARG_COUNT')
			return roundValue(asNumber(args[0]), args[1])
		case 'IF':
			if (args.length !== 3) throw new Error('IF_ARG_COUNT')
			return asBoolean(args[0]) ? args[1] : args[2]
		case 'SUM':
			return args.reduce((sum, item) => sum + asNumber(item), 0)
		case 'AVERAGE':
			if (!args.length) return 0
			return args.reduce((sum, item) => sum + asNumber(item), 0) / args.length
		case 'MIN':
			if (!args.length) throw new Error('MIN_ARG_COUNT')
			return Math.min(...args.map((item) => asNumber(item)))
		case 'MAX':
			if (!args.length) throw new Error('MAX_ARG_COUNT')
			return Math.max(...args.map((item) => asNumber(item)))
		case 'COUNT':
			return args.filter((item) => !isEmptyModelValue(item)).length
		default:
			throw new Error(`UNKNOWN_FUNC:${name}`)
	}
}

class FormulaExprParser {
	constructor(tokens) {
		this.tokens = tokens
		this.pos = 0
	}

	parseExpression() {
		const value = this.parseComparison()
		if (this.peek()) throw new Error('TRAILING_TOKENS')
		return value
	}

	peek() {
		return this.tokens[this.pos]
	}

	consume() {
		const token = this.tokens[this.pos]
		if (!token) throw new Error('UNEXPECTED_EOF')
		this.pos += 1
		return token
	}

	parseComparison() {
		let left = this.parseAdditive()
		while (true) {
			const token = this.peek()
			if (token?.type === 'op' && COMPARE_OPS.has(token.value)) {
				this.consume()
				const right = this.parseAdditive()
				left = compareValues(token.value, left, right)
			} else {
				break
			}
		}
		return left
	}

	parseAdditive() {
		let left = this.parseMultiplicative()
		while (true) {
			const token = this.peek()
			if (token?.type === 'op' && (token.value === '+' || token.value === '-')) {
				this.consume()
				const right = this.parseMultiplicative()
				const ln = asNumber(left)
				const rn = asNumber(right)
				left = token.value === '+' ? ln + rn : ln - rn
			} else {
				break
			}
		}
		return left
	}

	parseMultiplicative() {
		let left = this.parseUnary()
		while (true) {
			const token = this.peek()
			if (token?.type === 'op' && (token.value === '*' || token.value === '/')) {
				this.consume()
				const right = this.parseUnary()
				const ln = asNumber(left)
				const rn = asNumber(right)
				left = token.value === '*' ? ln * rn : ln / rn
			} else {
				break
			}
		}
		return left
	}

	parseUnary() {
		const token = this.peek()
		if (token?.type === 'op' && (token.value === '+' || token.value === '-')) {
			this.consume()
			const value = asNumber(this.parseUnary())
			return token.value === '-' ? -value : value
		}
		return this.parsePrimary()
	}

	parsePrimary() {
		const token = this.peek()
		if (!token) throw new Error('UNEXPECTED_EOF')
		if (token.type === 'number') {
			this.consume()
			return token.value
		}
		if (token.type === 'string') {
			this.consume()
			return token.value
		}
		if (token.type === 'ident') {
			const name = token.name
			this.consume()
			if (this.peek()?.type !== 'lparen') throw new Error('EXPECTED_CALL')
			this.consume()
			const args = this.parseArgumentList()
			if (this.peek()?.type !== 'rparen') throw new Error('UNBALANCED_PAREN')
			this.consume()
			return callFormulaFunction(name, args)
		}
		if (token.type === 'lparen') {
			this.consume()
			const value = this.parseComparison()
			if (this.peek()?.type !== 'rparen') throw new Error('UNBALANCED_PAREN')
			this.consume()
			return value
		}
		throw new Error('UNEXPECTED_TOKEN')
	}

	parseArgumentList() {
		const args = []
		if (this.peek()?.type === 'rparen') return args
		args.push(this.parseComparison())
		while (this.peek()?.type === 'comma') {
			this.consume()
			args.push(this.parseComparison())
		}
		return args
	}
}

function normalizeFormulaResult(value) {
	if (typeof value === 'boolean') return value ? 1 : 0
	if (typeof value === 'number') {
		return Number.isFinite(value) ? value : null
	}
	return String(value)
}

/** 替换字段引用后的表达式求值（defaultFormula 展开聚合后也会走这里） */
export function evaluateSubstitutedExpression(expr, allowedFuncs = FORMULA_MVP_FUNCS) {
	try {
		const tokens = tokenizeExpression(expr, allowedFuncs)
		const parser = new FormulaExprParser(tokens)
		const raw = parser.parseExpression()
		const value = normalizeFormulaResult(raw)
		if (value === null) return { ok: false, value: null, error: 'NON_FINITE_RESULT' }
		return { ok: true, value }
	} catch (error) {
		const message = error instanceof Error ? error.message : 'EVAL_ERROR'
		return { ok: false, value: null, error: message }
	}
}

/**
 * formulaText：{字段名} 替换后求值
 * @returns {{ ok: boolean, value: number|string|null, error?: string }}
 */
export function evaluateFormula(formulaText, model, labelToModelKey) {
	const raw = String(formulaText ?? '').trim()
	if (!raw) return { ok: false, value: null, error: 'EMPTY_FORMULA' }

	const deps = parseFormulaDependencyLabels(raw)
	for (const label of deps) {
		const key = labelToModelKey.get(label.trim())
		if (!key) {
			return { ok: false, value: null, error: `UNKNOWN_FIELD:${label}` }
		}
		if (isEmptyModelValue(model[key])) {
			return { ok: true, value: null }
		}
	}

	const substituted = substituteFieldRefs(raw, model, labelToModelKey)
	if (!substituted.ok) {
		if ('nullResult' in substituted && substituted.nullResult) {
			return { ok: true, value: null }
		}
		return { ok: false, value: null, error: substituted.error }
	}
	return evaluateSubstitutedExpression(substituted.expr, FORMULA_MVP_FUNCS)
}
