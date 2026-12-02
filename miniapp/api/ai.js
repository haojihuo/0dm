import request from '@/utils/core/request.js'

/**
 * AI 搭建工作台（ai-service，经网关 /api/v1/ai-generator/* 代理）。
 *
 * 契约与 PC 端 `vueweb/src/service/api/ai-studio.ts` 一致：
 *  - 响应体是 `{ data }`（列表接口是 `{ data, meta }`），没有 code 字段，这里统一剥一层
 *  - 开回合的接口（澄清 / 目录 / 对话）回 202 + `{ session, turn, started }`，过程在事件流里，
 *    小程序没有 EventSource，用 `GET sessions/{id}/events?after=` 轮询（见 utils/ai/studio.js）
 *  - 套餐额度不够时 PlanGate 返回 403 AI_NOT_IN_PLAN / 409 AI_QUOTA_EXCEEDED，错误对象带 `code`
 */

const BASE = '/api/v1/ai-generator'
const JSON_HEADER = { 'content-type': 'application/json' }

const unwrap = (body) => (body && typeof body === 'object' && 'data' in body ? body.data : body)

function get(path, params, timeout = 20000) {
	const query = params
		? Object.keys(params)
			.filter((k) => params[k] !== undefined && params[k] !== null && params[k] !== '')
			.map((k) => `${encodeURIComponent(k)}=${encodeURIComponent(params[k])}`)
			.join('&')
		: ''
	return request({
		url: `${BASE}${path}${query ? `?${query}` : ''}`,
		method: 'GET',
		header: JSON_HEADER,
		timeout
	}).then(unwrap)
}

function post(path, data = {}, timeout = 60000) {
	return request({
		url: `${BASE}${path}`,
		method: 'POST',
		data,
		header: JSON_HEADER,
		timeout
	}).then(unwrap)
}

function del(path, timeout = 20000) {
	return request({ url: `${BASE}${path}`, method: 'DELETE', header: JSON_HEADER, timeout }).then(unwrap)
}

export const QUOTA_ERROR_CODES = ['AI_QUOTA_EXCEEDED', 'AI_NOT_IN_PLAN']

/** 是不是「点数不够 / 套餐不含 AI」这类要引导去套餐页的错误 */
export const isQuotaError = (error) => !!error && QUOTA_ERROR_CODES.includes(error.code)

// ---------- 额度 ----------

export const fetchAiQuota = () => get('/quota')

/**
 * 用量明细（一行 = 一次模型调用），倒序分页：{ data: [...], meta: { current_page, last_page, per_page, total, tokens_per_point } }
 * @param {{ period?: string, scene?: string, page?: number, per_page?: number }} params
 */
export function fetchAiLedger(params = {}) {
	const query = Object.keys(params)
		.filter((k) => params[k] !== undefined && params[k] !== null && params[k] !== '')
		.map((k) => `${encodeURIComponent(k)}=${encodeURIComponent(params[k])}`)
		.join('&')
	return request({
		url: `${BASE}/quota/ledger${query ? `?${query}` : ''}`,
		method: 'GET',
		header: { 'content-type': 'application/json' },
		timeout: 20000
	}).then((body) => ({
		data: Array.isArray(body && body.data) ? body.data : [],
		meta: (body && body.meta) || {}
	}))
}

/** 企业套餐中心总览（网关 overlay PlanCenterBridgeController，只读）：subscription / current_plan / catalog / usage / contact / bridge */
export const fetchPlanOverview = () =>
	request({ url: '/api/v1/plan-center/overview', method: 'GET', header: { 'content-type': 'application/json' }, timeout: 20000 })

// ---------- 会话 ----------

/** 只列工作台会话（mode=studio），按更新时间倒序 */
export const fetchStudioSessions = (params = {}) =>
	get('/sessions', { mode: 'studio', per_page: params.per_page || 50, phase: params.phase })

export const createStudioSession = (input) =>
	post(
		'/sessions',
		{
			intent_text: input.intent_text,
			system_name: input.system_name || undefined,
			mode: 'studio'
		},
		120000
	)

export const fetchStudioView = (sessionId) => get(`/sessions/${sessionId}/studio`)

/** conversation=1：只回人话（状态行 / 深度思考 / AI 说的话），不带模型原始 JSON */
export const fetchStudioMessages = (sessionId) => get(`/sessions/${sessionId}/messages`, { conversation: 1 })

export const archiveStudioSession = (sessionId) => del(`/sessions/${sessionId}`)

// ---------- 需求确认 ----------

export const generateStudioClarify = (sessionId, supplement) =>
	post(`/sessions/${sessionId}/clarify`, supplement ? { supplement } : {})

/** 答案值是选项 key；用户自填用 `custom:<文本>`。confirm=true 时服务端复核后直接规划目录 */
export const answerStudioClarify = (sessionId, input) =>
	post(`/sessions/${sessionId}/clarify/answers`, {
		selected_module_keys: input.selected_module_keys,
		answers: input.answers || {},
		confirm: input.confirm === true
	})

export const adoptStudioRecommended = (sessionId, confirm) =>
	post(`/sessions/${sessionId}/clarify/adopt-recommended`, { confirm: confirm === true })

// ---------- 目录 ----------

export const generateStudioOutline = (sessionId) => post(`/sessions/${sessionId}/outline`)

export const confirmStudioStage = (sessionId) => post(`/sessions/${sessionId}/confirm`, {}, 60000)

// ---------- 回合事件 ----------

export const fetchStudioEvents = (sessionId, after) =>
	get(`/sessions/${sessionId}/events`, { after: Math.max(0, Number(after) || 0) })

// ---------- 流水线 ----------

export const startStudioPipeline = (sessionId) => post(`/sessions/${sessionId}/pipeline/start`)
export const fetchStudioPipelineStatus = (sessionId) => get(`/sessions/${sessionId}/pipeline/status`)
export const stopStudioPipeline = (sessionId) => post(`/sessions/${sessionId}/pipeline/stop`)
export const autofixStudioPipeline = (sessionId) => post(`/sessions/${sessionId}/pipeline/autofix`, {}, 300000)

// ---------- 对话修改 ----------

export const chatStudio = (sessionId, text) => post(`/sessions/${sessionId}/chat`, { text }, 300000)
export const fetchStudioPendingProposal = (sessionId) => get(`/sessions/${sessionId}/proposals/pending`)
export const answerStudioProposal = (sessionId, proposalId, answers) =>
	post(`/sessions/${sessionId}/proposals/${proposalId}/answer`, { answers }, 300000)
export const acceptStudioProposal = (sessionId, proposalId) =>
	post(`/sessions/${sessionId}/proposals/${proposalId}/accept`, {}, 120000)
export const rejectStudioProposal = (sessionId, proposalId) =>
	post(`/sessions/${sessionId}/proposals/${proposalId}/reject`, {}, 30000)

// ---------- 发布 / 同步 ----------

/** 202：网关队列里跑，拿 run.id 去 fetchStudioPublishStatus 轮询 */
export const publishStudio = (sessionId, options = {}) =>
	post(`/sessions/${sessionId}/publish`, { demo_data: options.demo_data === true }, 60000)

export const syncStudio = (sessionId) => post(`/sessions/${sessionId}/sync`, {}, 60000)

/** 不传 kind 看发布 / 同步；kind=demo 看演示数据那一趟 */
export const fetchStudioPublishStatus = (sessionId, kind) =>
	get(`/sessions/${sessionId}/import`, kind ? { kind } : undefined)
