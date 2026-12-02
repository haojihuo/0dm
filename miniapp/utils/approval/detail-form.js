/** 退回给发起人时的特殊 node_id */
export const ROLLBACK_TARGET_INITIATOR = '__initiator__'

function branchChildren(node) {
	if (!Array.isArray(node?.branches)) return []
	return node.branches.flatMap((branch) => {
		const children = branch?.children
		return Array.isArray(children) ? children : []
	})
}

function findSnapshotNode(nodes, nodeId) {
	const queue = Array.isArray(nodes) ? [...nodes] : []
	while (queue.length) {
		const node = queue.shift()
		if (!node || typeof node !== 'object') continue
		if (String(node.id ?? '') === nodeId) return node
		queue.push(...branchChildren(node))
	}
	return null
}

/** 审批节点「退回」按钮配置（对齐 PC readRollbackConfig） */
export function readRollbackConfig(flowSnapshot, nodeId) {
	const off = {
		enabled: false,
		label: '退回',
		commentRequired: true,
		resumeMode: 'restart'
	}
	const id = String(nodeId || '').trim()
	if (!id) return off

	const node = findSnapshotNode(flowSnapshot?.nodes, id)
	if (!node || !Array.isArray(node.buttons)) return off

	const raw = node.buttons.find((b) => b && typeof b === 'object' && b.key === 'rollback')
	if (!raw || raw.enabled !== true) return off

	const mode = String(raw.resumeMode ?? 'restart')
	return {
		enabled: true,
		label: String(raw.label || '') || '退回',
		commentRequired: raw.commentRequired !== false,
		resumeMode: mode === 'current' || mode === 'actor' ? mode : 'restart'
	}
}

/** 流程快照中节点配置为 hidden 的字段 id */
export function collectHiddenFieldIds(flowSnapshot, nodeId) {
	const hidden = new Set()
	const id = String(nodeId || '').trim()
	if (!id) return hidden

	const node = findSnapshotNode(flowSnapshot?.nodes, id)
	if (!node || !Array.isArray(node.fields)) return hidden

	for (const raw of node.fields) {
		if (!raw || typeof raw !== 'object') continue
		const fieldId = String(raw.fieldId ?? '').trim()
		if (fieldId && raw.visibility === 'hidden') hidden.add(fieldId)
	}
	return hidden
}

function walkRuntimeFields(fields, visitor) {
	for (const field of fields || []) {
		visitor(field)
		if (field.type === 'tabs') {
			for (const pane of Object.values(field.tabsPaneFieldsByTabId || {})) {
				walkRuntimeFields(pane, visitor)
			}
		} else if (field.type === 'subform') {
			walkRuntimeFields(field.subformColumnFields || [], visitor)
		}
	}
}

/** 按 hidden / editable 白名单调整字段树（浅拷贝顶层数组） */
export function applyApprovalFieldPermissions(fields, { hiddenIds = new Set(), editableIds = null, editAll = false } = {}) {
	const cloned = (fields || []).map((field) => ({ ...field }))
	walkRuntimeFields(cloned, (field) => {
		if (hiddenIds.has(field.id)) {
			field.visible = false
			return
		}
		if (editAll) return
		if (editableIds instanceof Set && editableIds.size > 0) {
			if (!editableIds.has(field.id)) {
				field.readonly = true
			}
		}
	})
	return cloned.filter((field) => field.visible !== false)
}

export function resolveHiddenFieldIds(instance, myTask) {
	if (Array.isArray(instance?.hidden_field_ids)) {
		return new Set(instance.hidden_field_ids.map(String))
	}
	return collectHiddenFieldIds(instance?.flow_snapshot, myTask?.node_id)
}

export function resolveEditableFieldIds(instance) {
	const ids = instance?.editable_field_ids
	if (!Array.isArray(ids)) return new Set()
	return new Set(ids.map(String))
}

/**
 * 从 flow_snapshot 读取节点手写签名配置（对齐 PC readSignatureConfig）
 * @returns {{ enabled: boolean, required: boolean }}
 */
export function readSignatureConfig(flowSnapshot, nodeId) {
	const off = { enabled: false, required: false }
	const id = String(nodeId || '').trim()
	if (!id) return off

	const node = findSnapshotNode(flowSnapshot?.nodes, id)
	const raw =
		node?.signature && typeof node.signature === 'object'
			? node.signature
			: null
	const enabled = raw?.enabled === true
	return { enabled, required: enabled && raw?.required === true }
}
