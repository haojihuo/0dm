/**
 * 从公式文本中解析 `{字段名}` 占位符内的名称（不含花括号）。
 */
export function parseFormulaDependencyLabels(formulaText) {
	const s = String(formulaText ?? '')
	const out = []
	let i = 0
	while (i < s.length) {
		const open = s.indexOf('{', i)
		if (open < 0) break
		const close = s.indexOf('}', open + 1)
		if (close < 0) break
		const inner = s.slice(open + 1, close).trim()
		if (inner) out.push(inner)
		i = close + 1
	}
	return out
}
