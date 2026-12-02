import request from '@/utils/core/request.js'
import { getConfig } from '@/utils/core/config.js'
import { useUserStore } from '@/store/user.js'

function buildScopeHeaders(systemAppId = '') {
	const userStore = useUserStore()
	const headers = {
		'content-type': 'application/json'
	}
	if (systemAppId !== '' && systemAppId !== undefined && systemAppId !== null) {
		headers['X-System-Id'] = String(systemAppId)
	}
	if (userStore.companyId) {
		headers['X-Company-Id'] = String(userStore.companyId)
	}
	return headers
}

function getDfAppId() {
	return getConfig('DF_APP_ID') || '1'
}

function getDfApiPrefix() {
	return getConfig('DF_API_PREFIX') || '/api/v1/data-factory'
}

function buildQueryString(params = {}) {
	return Object.entries(params)
		.filter(([, value]) => value !== undefined && value !== null && String(value).trim() !== '')
		.map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(value)}`)
		.join('&')
}

/**
 * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/aggregate/definition
 */
export function fetchAggregateDraftSchema(systemAppId, columnId) {
	return request({
		url: `/api/v1/system-apps/${systemAppId}/columns/${columnId}/aggregate/definition`,
		method: 'GET',
		header: buildScopeHeaders(systemAppId)
	})
}

/**
 * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/aggregate/published
 * 对齐 dashboard published：403 / schema 为空 → null，不得回退草稿。
 */
export async function fetchAggregatePublishedSchema(systemAppId, columnId) {
	if (!systemAppId || !columnId) return null
	try {
		const payload = await request({
			url: `/api/v1/system-apps/${systemAppId}/columns/${columnId}/aggregate/published`,
			method: 'GET',
			header: buildScopeHeaders(systemAppId)
		})
		if (!payload || typeof payload !== 'object') return null
		const schema = payload.schema
		if (!schema || typeof schema !== 'object') return null
		return payload
	} catch (error) {
		if (error?.statusCode === 403 || error?.statusCode === 404 || error?.statusCode === 204) {
			return null
		}
		throw error
	}
}

/**
 * GET /api/v1/data-factory/flows/{flowId}/output-data
 */
export function fetchAggregateOutputData(flowId, { page = 1, per_page = 20 } = {}, systemAppId = '') {
	const query = buildQueryString({
		app_id: getDfAppId(),
		page,
		per_page
	})
	return request({
		url: `${getDfApiPrefix()}/flows/${flowId}/output-data?${query}`,
		method: 'GET',
		header: buildScopeHeaders(systemAppId)
	})
}

export { fetchColumnEffectiveAccess } from '@/api/form.js'
