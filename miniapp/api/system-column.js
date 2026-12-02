import request from '@/utils/core/request.js'

/**
 * GET /api/v1/system-apps/{systemAppId}/columns
 * 扁平栏目列表（审批列表补全栏目名，对齐 PC fetchSystemColumnList）
 * @param {number|string} systemAppId
 */
export function fetchSystemColumnList(systemAppId) {
	return request({
		url: `/api/v1/system-apps/${systemAppId}/columns`,
		method: 'GET',
		header: {
			'content-type': 'application/json'
		}
	})
}

/**
 * GET /api/v1/system-apps/{systemAppId}/columns/visible-tree
 * CUBE 运行态：当前用户可见栏目树
 * @param {number|string} systemAppId
 */
export function fetchVisibleSystemColumnTree(systemAppId) {
	return request({
		url: `/api/v1/system-apps/${systemAppId}/columns/visible-tree`,
		method: 'GET',
		header: {
			'content-type': 'application/json'
		}
	})
}
