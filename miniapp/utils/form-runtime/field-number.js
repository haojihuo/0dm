export function isPercentNumberFormat(field) {
	return field?.specialSettings?.numberFormat === 'percent'
}

export function getNumberFieldConfig(field) {
	const ss = field?.specialSettings || {}
	const isPercent = isPercentNumberFormat(field)
	const showThousandsSeparator = ss.showThousandsSeparator === true && !isPercent
	const useFormatted = showThousandsSeparator || isPercent
	const keepDecimalDigits = ss.keepDecimalDigits === true
	let precision = Number(ss.precision)
	if (!Number.isFinite(precision) || precision < 0) precision = 0
	if (precision > 6) precision = 6

	const placeholderRaw = ss.placeholder
	const placeholder = typeof placeholderRaw === 'string' && placeholderRaw.trim()
		? placeholderRaw.trim()
		: (isPercent ? '请输入百分比' : '请输入数字')

	return {
		isPercent,
		showThousandsSeparator,
		useFormatted,
		keepDecimalDigits,
		precision,
		placeholder
	}
}

export function toPercentDisplayNumber(value, precision, keepDecimalDigits) {
	if (value === '' || value === null || value === undefined) return ''
	const n = Number(value)
	if (!Number.isFinite(n)) return ''
	const display = n * 100
	if (keepDecimalDigits && Number.isFinite(precision)) {
		return display.toFixed(precision)
	}
	return String(display)
}

export function toPercentModelNumber(displayValue, precision, keepDecimalDigits) {
	const text = String(displayValue ?? '').replace(/%/g, '').trim()
	if (!text) return ''
	const n = Number(text)
	if (!Number.isFinite(n)) return displayValue
	let model = n / 100
	if (keepDecimalDigits && Number.isFinite(precision)) {
		const factor = 10 ** (precision + 2)
		model = Math.round(model * factor) / factor
	}
	return model
}

export function formatThousandsDisplay(value, precision, keepDecimalDigits) {
	if (value === '' || value === null || value === undefined) return ''
	const n = Number(value)
	if (!Number.isFinite(n)) return String(value)
	const options = keepDecimalDigits
		? { minimumFractionDigits: precision, maximumFractionDigits: precision }
		: { maximumFractionDigits: 20 }
	return n.toLocaleString('en-US', options)
}

export function parseThousandsInput(text) {
	const cleaned = String(text ?? '').replace(/,/g, '').trim()
	if (!cleaned) return ''
	const n = Number(cleaned)
	return Number.isFinite(n) ? n : text
}

export function formatNumberForDisplay(field, modelValue) {
	const cfg = getNumberFieldConfig(field)
	if (modelValue === '' || modelValue === null || modelValue === undefined) return ''
	if (cfg.isPercent) {
		return toPercentDisplayNumber(modelValue, cfg.precision, cfg.keepDecimalDigits)
	}
	if (cfg.showThousandsSeparator) {
		return formatThousandsDisplay(modelValue, cfg.precision, cfg.keepDecimalDigits)
	}
	return String(modelValue)
}

export function parseNumberFromDisplay(field, displayText) {
	const cfg = getNumberFieldConfig(field)
	const text = String(displayText ?? '').trim()
	if (!text) return ''
	if (cfg.isPercent) {
		return toPercentModelNumber(text, cfg.precision, cfg.keepDecimalDigits)
	}
	if (cfg.showThousandsSeparator) {
		return parseThousandsInput(text)
	}
	const n = Number(text)
	return Number.isFinite(n) ? n : text
}

export function normalizeNumberValue(value) {
	if (value === '' || value === null || value === undefined) return null
	const n = Number(value)
	return Number.isFinite(n) ? n : value
}
