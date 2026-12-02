import { reactive } from 'vue'
import { getStorage, setStorage, getStorageJSON, setStorageJSON } from '@/utils/core/storage.js'

const LARGE_FONT_KEY = 'app_ui_large_font'
const AI_POINTS_KEY = 'app_mock_ai_points'
const AI_BUILD_SESSIONS_KEY = 'app_mock_ai_build_sessions'
const AI_REPORTS_KEY = 'app_mock_ai_reports'

const DEFAULT_AI_POINTS = {
	balance: 1860,
	monthlyLimit: 2000,
	monthlyUsed: 386.5,
	bonusBalance: 246.5,
	planName: '企业尊享版 · AI智造套餐',
	resetsAt: '12月01日 00:00',
	scenes: [
		{ key: 'generate', label: 'AI 搭建系统', points: 185.0, calls: 12, color: '#2b6eff' },
		{ key: 'insight', label: 'AI 智能问数', points: 112.5, calls: 29, color: '#00b894' },
		{ key: 'report', label: '报告生成与导出', points: 64.0, calls: 6, color: '#7c4dff' },
		{ key: 'demo', label: '演示数据与优化', points: 25.0, calls: 4, color: '#ff9f43' }
	],
	ledger: [
		{ id: 'L101', title: 'AI 问数 · 10月各车间隐患整改率对比', scene: 'AI 问数', time: '今天 14:22', delta: -9.5, model: 'DeepSeek-V3 (缓存命中 74%)' },
		{ id: 'L102', title: '生成《10月安全生产与隐患治理月度报告》', scene: '报告生成', time: '今天 11:08', delta: -18.0, model: 'DeepSeek-R1 推理增强' },
		{ id: 'L103', title: '搭建「厂区访客与动火作业审批系统」蓝图', scene: 'AI 搭建', time: '昨天 17:45', delta: -42.0, model: 'DeepSeek-V3' },
		{ id: 'L104', title: '新签企业赠送 AI 算力加油包', scene: '套餐赠送', time: '11-01 09:00', delta: +500.0, model: '系统发放' },
		{ id: 'L105', title: '对话修改：为隐患排查单增加现场照片与签名', scene: 'AI 搭建', time: '10-30 16:12', delta: -6.8, model: 'DeepSeek-V3' }
	]
}

const DEFAULT_BUILD_SESSIONS = [
	{
		id: 'S201',
		name: '安全生产双控与隐患治理系统',
		domain: '安全生产专家',
		phase: 'published',
		phaseLabel: '已发布上线',
		updatedAt: '10分钟前',
		formsCount: 8,
		flowsCount: 3,
		dashboardsCount: 2,
		printsCount: 2,
		summary: '覆盖风险分级管控、隐患随手拍、整改复查闭环、特种作业票与安全驾驶舱'
	},
	{
		id: 'S202',
		name: '设备点检与预防性维保管理',
		domain: '设备工程专家',
		phase: 'ready',
		phaseLabel: '待发布 · 校验通过',
		updatedAt: '2小时前',
		formsCount: 6,
		flowsCount: 2,
		dashboardsCount: 1,
		printsCount: 2,
		summary: '设备台账、日点检计划、异常报修单、备件领用与MTBF维保统计看板'
	},
	{
		id: 'S203',
		name: '供应商准入与采购合同协同',
		domain: 'ERP 经营专家',
		phase: 'clarified',
		phaseLabel: '需求追问中',
		updatedAt: '昨天',
		formsCount: 5,
		flowsCount: 2,
		dashboardsCount: 1,
		printsCount: 1,
		summary: '供应商资质建档、比价立项、采购合同会签与到货验收单'
	}
]

const DEFAULT_REPORTS = [
	{
		id: 'R301',
		title: '2026年10月安全生产与隐患治理月度分析报告',
		systemName: '安全生产管理系统',
		status: 'done',
		statusLabel: '已生成',
		createdAt: '2026-11-04 11:08',
		author: 'demo（企业超管）',
		pages: 6,
		wordCount: 3420,
		summary: '10月份共排查各类隐患 128 项，按期整改完成 121 项，综合整改率 94.5%（环比提升 3.2%）。重大与较大风险点全部受控，二车间动火与高处作业票耗用集中，建议11月重点加强外包施工班组进场前交底。',
		kpis: [
			{ label: '隐患排查总数', value: '128 项', trend: '+12.3%' },
			{ label: '按期整改率', value: '94.5%', trend: '+3.2%' },
			{ label: '高风险作业票', value: '37 张', trend: '-8.0%' },
			{ label: '安全培训合格率', value: '98.2%', trend: '+1.5%' }
		],
		sections: [
			{
				heading: '一、总体安全态势与核心指标',
				body: '本周期内企业安全生产形势总体平稳，未发生轻伤及以上生产安全事故。三大车间共执行日常点检 640 次，发现一般隐患 123 项、重点督办隐患 5 项，均已落实责任人与整改期限。',
				table: {
					columns: ['责任部门', '排查隐患', '已整改', '整改率', '逾期数'],
					rows: [
						['一车间（机加）', '46', '45', '97.8%', '0'],
						['二车间（装配）', '52', '47', '90.4%', '2'],
						['仓储物流部', '19', '18', '94.7%', '1'],
						['公用工程部', '11', '11', '100.0%', '0']
					]
				}
			},
			{
				heading: '二、薄弱环节与高频问题诊断',
				body: '1. 二车间临时用电与动火作业监护记录偶有漏签，占本月问题项的 28.4%；\n2. 仓储叉车充电区灭火器月度点检存在 2 处超期未复检；\n3. 外协单位新入场人员三级安全教育档案归档滞后平均 1.8 天。'
			},
			{
				heading: '三、下月改进建议与督办计划',
				body: '1. 将动火作业票升级为「现场拍照 + 监护人电子手写签名」强制校验；\n2. 对二车间开展为期两周的违章专项纠察；\n3. 通过小程序问卷组织全员冬季防火与用电安全线上考试（60分及格）。'
			}
		],
		conclusions: [
			'综合整改率连续 3 个月保持在 92% 以上，制度执行力稳步提升',
			'二车间装配线与外协作业仍是风险防控的重点区域'
		]
	},
	{
		id: 'R302',
		title: '三季度关键设备点检异常与维保工时专题报告',
		systemName: '设备点检管理系统',
		status: 'done',
		statusLabel: '已生成',
		createdAt: '2026-11-02 16:30',
		author: 'demo（企业超管）',
		pages: 5,
		wordCount: 2680,
		summary: '三季度共完成点检任务 1,842 单，检出异常 43 起，平均响应时长由 46 分钟缩短至 28 分钟。数控加工中心主轴温升报警占异常总数的 34.8%，建议调整润滑冷却巡检频次。',
		kpis: [
			{ label: '点检计划执行率', value: '99.1%', trend: '+0.8%' },
			{ label: '异常平均响应', value: '28 分钟', trend: '-39.1%' },
			{ label: '预防性维保占比', value: '76.4%', trend: '+9.5%' },
			{ label: '备件周转天数', value: '14.2 天', trend: '-2.1天' }
		],
		sections: [
			{
				heading: '一、设备运行可靠性概览',
				body: 'A类关键设备综合完好率达 98.7%，非计划停机总时长 11.5 小时，同比下降 24%。',
				table: {
					columns: ['设备类型', '台套数', '异常次数', '平均修复(h)', '完好率'],
					rows: [
						['CNC加工中心', '18', '15', '1.4', '98.2%'],
						['自动喷涂线', '4', '9', '2.1', '96.5%'],
						['特种行车/叉车', '12', '6', '0.8', '99.4%'],
						['空压与动力站', '6', '3', '0.6', '99.8%']
					]
				}
			},
			{
				heading: '二、维保策略优化建议',
				body: '建议对连续运行超 3,000 小时的 5 台 CNC 主轴轴承提前安排预防性更换，并将冷却液浓度检测纳入班前必检项。'
			}
		],
		conclusions: [
			'点检数字化后异常发现提前量显著改善，突发故障率下降近四分之一'
		]
	},
	{
		id: 'R303',
		title: '全厂能耗异常波动与班组产出效率周报',
		systemName: '安全生产管理系统',
		status: 'running',
		statusLabel: 'AI 撰写中 · 68%',
		createdAt: '刚刚',
		author: 'demo（企业超管）',
		pages: 4,
		wordCount: 1890,
		summary: '正在汇总各车间电表峰值、空压机负载率与班组工时数据，预计还需 25 秒生成完整图表与结论…',
		kpis: [
			{ label: '单位产值能耗', value: '0.42 kWh', trend: '-4.1%' },
			{ label: '空压站卸载率', value: '18.6%', trend: '-2.3%' }
		],
		sections: [
			{
				heading: '一、数据采集中',
				body: 'AI 正在核对第 3 步取数结果并交叉校验表内合计项…'
			}
		],
		conclusions: []
	}
]

const state = reactive({
	/** 是否开启简易大字版（适老/一线巡检模式）：开启后 TabBar 切换为 4 栏（首页/工作/消息/我的），字号与触控区放大 */
	largeFontMode: getStorage(LARGE_FONT_KEY, '0') === '1',
	/** 中央 AI 动作抽屉是否展开 */
	aiSheetVisible: false,
	/** AI 点数状态 */
	aiPoints: getStorageJSON(AI_POINTS_KEY, DEFAULT_AI_POINTS) || DEFAULT_AI_POINTS,
	/** AI 搭建会话列表 */
	buildSessions: getStorageJSON(AI_BUILD_SESSIONS_KEY, DEFAULT_BUILD_SESSIONS) || DEFAULT_BUILD_SESSIONS,
	/** AI 报告列表 */
	reports: getStorageJSON(AI_REPORTS_KEY, DEFAULT_REPORTS) || DEFAULT_REPORTS
})

function persistPoints() {
	setStorageJSON(AI_POINTS_KEY, state.aiPoints)
}

function persistBuildSessions() {
	setStorageJSON(AI_BUILD_SESSIONS_KEY, state.buildSessions)
}

function persistReports() {
	setStorageJSON(AI_REPORTS_KEY, state.reports)
}

export function useUiModeStore() {
	return {
		state,

		get largeFontMode() {
			return state.largeFontMode
		},
		get aiSheetVisible() {
			return state.aiSheetVisible
		},
		get aiPoints() {
			return state.aiPoints
		},
		get buildSessions() {
			return state.buildSessions
		},
		get reports() {
			return state.reports
		},

		setLargeFontMode(enabled) {
			state.largeFontMode = !!enabled
			setStorage(LARGE_FONT_KEY, state.largeFontMode ? '1' : '0')
		},

		toggleLargeFontMode() {
			this.setLargeFontMode(!state.largeFontMode)
			return state.largeFontMode
		},

		openAiSheet() {
			state.aiSheetVisible = true
		},

		closeAiSheet() {
			state.aiSheetVisible = false
		},

		/**
		 * 用 ai-service 的真实额度摘要（GET ai-generator/quota）刷新点数状态，
		 * 首页 / 我的 / 工作 / Tab 抽屉上的余额都读这里。unlimited 时 balance 为 null（显示「不限」）。
		 * @param {object} quota  { limit, used, remaining, unlimited, resets_at_label, percent, ... }
		 * @param {string} [planName]
		 */
		applyAiQuota(quota, planName) {
			if (!quota || typeof quota !== 'object') return
			const unlimited = !!quota.unlimited
			const used = Number(quota.used || 0)
			const limit = unlimited ? null : Number(quota.limit || 0)
			state.aiPoints = {
				...state.aiPoints,
				unlimited,
				balance: unlimited ? null : Math.max(0, Number(quota.remaining >= 0 ? quota.remaining : limit - used)),
				monthlyLimit: limit,
				monthlyUsed: used,
				bonusBalance: 0,
				percent: Number(quota.percent || 0),
				resetsAt: quota.resets_at_label || state.aiPoints.resetsAt,
				planName: planName || state.aiPoints.planName,
				inPlan: quota.in_plan !== false,
				enforced: !!quota.enforced,
				syncedAt: Date.now()
			}
			persistPoints()
		},

		consumeAiPoints(points, title, scene = 'AI 智造', model = 'DeepSeek-V3') {
			const cost = Math.max(0, Number(points) || 0)
			const nextBalance = Math.max(0, Number((state.aiPoints.balance - cost).toFixed(1)))
			const nextUsed = Number((state.aiPoints.monthlyUsed + cost).toFixed(1))
			state.aiPoints = {
				...state.aiPoints,
				balance: nextBalance,
				monthlyUsed: nextUsed,
				ledger: [
					{
						id: `L${Date.now()}`,
						title: title || 'AI 智能调用',
						scene,
						time: '刚刚',
						delta: -cost,
						model
					},
					...(state.aiPoints.ledger || [])
				]
			}
			persistPoints()
		},

		rechargeAiPoints(pack) {
			const addPoints = Number(pack?.points || 0) + Number(pack?.bonus || 0)
			if (addPoints <= 0) return
			state.aiPoints = {
				...state.aiPoints,
				balance: Number((state.aiPoints.balance + addPoints).toFixed(1)),
				bonusBalance: Number((state.aiPoints.bonusBalance + Number(pack?.bonus || 0)).toFixed(1)),
				ledger: [
					{
						id: `L${Date.now()}`,
						title: `充值到账：${pack.title}${pack.bonus ? `（含赠 ${pack.bonus} 点）` : ''}`,
						scene: '点数充值',
						time: '刚刚',
						delta: +addPoints,
						model: `实付 ¥${pack.price}`
					},
					...(state.aiPoints.ledger || [])
				]
			}
			persistPoints()
		},

		prependBuildSession(session) {
			state.buildSessions = [session, ...(state.buildSessions || []).filter((s) => s.id !== session.id)]
			persistBuildSessions()
		},

		updateBuildSession(id, patch) {
			state.buildSessions = (state.buildSessions || []).map((item) =>
				item.id === id ? { ...item, ...patch } : item
			)
			persistBuildSessions()
		},

		/** 用服务端真实会话列表整体替换本地缓存（首页「AI 智造动态」读这里） */
		replaceBuildSessions(list) {
			state.buildSessions = Array.isArray(list) ? list : []
			persistBuildSessions()
		},

		prependReport(report) {
			state.reports = [report, ...(state.reports || []).filter((r) => r.id !== report.id)]
			persistReports()
		}
	}
}
