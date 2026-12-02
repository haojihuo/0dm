/**
 * 将单元格/公式变量值解析为参与算术的数值（对齐 formulaNumericParse.ts）
 */
export function parseNumericish(value) {
	if (value == null) return 0
	if (typeof value === 'boolean') return value ? 1 : 0
	if (typeof value === 'number') return Number.isFinite(value) ? value : 0
	let s = String(value).trim()
	if (s === '') return 0
	const percentMatch = /^(-?[\d.,]+)\s*[%％]$/.exec(s)
	if (percentMatch) {
		const n = Number(percentMatch[1].replace(/,/g, ''))
		return Number.isFinite(n) ? n / 100 : 0
	}
	s = s.replace(/,/g, '')
	const n = Number(s)
	return Number.isFinite(n) ? n : 0
}
