/** 配置了 specialSettings.formulaText（非空白）即视为公式字段 */
export function isFormulaField(specialSettings) {
	const raw = specialSettings?.formulaText
	const text = typeof raw === 'string' ? raw.trim() : ''
	return text.length > 0
}
