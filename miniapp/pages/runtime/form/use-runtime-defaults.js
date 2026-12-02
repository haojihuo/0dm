/**
 * FormRuntime 默认值调度（对齐 PC form-runtime.vue）
 * init: custom → defaultFormulaText → linkage
 * watch: formulaText 立即；defaultFormula + linkage 200ms debounce
 */

import { watch, onUnmounted, ref } from 'vue'
import {
	applyCustomDefaultsToRuntimeModel,
	applyDefaultLinkagesToRuntimeModel,
	buildRuntimeLinkageDependencySignature,
	RUNTIME_LINKAGE_DEBOUNCE_MS
} from '@/utils/form-runtime/defaults/default-value-runtime-utils.js'
import {
	applyDefaultFormulasToRuntimeModel,
	collectFlatFormulaContextFields
} from '@/utils/form-runtime/formula/default-value-formula-runtime.js'
import { computeFormulaUpdatesForFlatModel } from '@/utils/form-runtime/formula/apply-formulas-model.js'

export function useRuntimeDefaults(options) {
	const {
		runtimeFields,
		formData,
		mode,
		editable
	} = options

	let linkageRefreshTimer = null
	let lastLinkageSignature = ''
	const linkageDefaultsInitializing = ref(false)

	function shouldRunDefaults() {
		const currentMode = typeof mode === 'function' ? mode() : mode?.value
		const canEdit = typeof editable === 'function' ? editable() : editable?.value
		return currentMode !== 'view' && canEdit !== false
	}

	function recalcRuntimeFormulas() {
		if (!shouldRunDefaults()) return
		const fields = runtimeFields?.value ?? runtimeFields
		if (!fields?.length) return
		const contextFields = collectFlatFormulaContextFields(fields)
		if (!contextFields.some((field) => String(field.specialSettings?.formulaText ?? '').trim())) return
		const patch = computeFormulaUpdatesForFlatModel(formData, contextFields)
		Object.assign(formData, patch)
	}

	async function applyRuntimeFormulaAndLinkageDefaults() {
		if (!shouldRunDefaults()) return
		if (linkageDefaultsInitializing.value) return
		const fields = runtimeFields?.value ?? runtimeFields
		if (!fields?.length) return

		applyDefaultFormulasToRuntimeModel(fields, formData, { recalculate: true })

		const signature = buildRuntimeLinkageDependencySignature(fields, formData)
		if (signature === lastLinkageSignature) return
		lastLinkageSignature = signature

		try {
			await applyDefaultLinkagesToRuntimeModel(fields, formData)
		} catch (error) {
			lastLinkageSignature = ''
			throw error
		}
	}

	function scheduleRuntimeLinkageDefaults() {
		if (!shouldRunDefaults()) return
		if (linkageDefaultsInitializing.value) return
		if (linkageRefreshTimer) clearTimeout(linkageRefreshTimer)
		linkageRefreshTimer = setTimeout(() => {
			linkageRefreshTimer = null
			applyRuntimeFormulaAndLinkageDefaults().catch(() => {})
		}, RUNTIME_LINKAGE_DEBOUNCE_MS)
	}

	async function initRuntimeDefaults() {
		if (!shouldRunDefaults()) return
		const fields = runtimeFields?.value ?? runtimeFields
		if (!fields?.length) return

		linkageDefaultsInitializing.value = true
		try {
			applyCustomDefaultsToRuntimeModel(fields, formData)
			applyDefaultFormulasToRuntimeModel(fields, formData)
			lastLinkageSignature = buildRuntimeLinkageDependencySignature(fields, formData)
			await applyDefaultLinkagesToRuntimeModel(fields, formData)
		} finally {
			linkageDefaultsInitializing.value = false
		}
	}

	watch(
		formData,
		() => {
			recalcRuntimeFormulas()
			scheduleRuntimeLinkageDefaults()
		},
		{ deep: true, immediate: true }
	)

	onUnmounted(() => {
		if (linkageRefreshTimer) clearTimeout(linkageRefreshTimer)
	})

	return {
		initRuntimeDefaults,
		recalcRuntimeFormulas
	}
}
