import { reactive } from 'vue'
import {
	STORAGE_KEYS,
	getStorage,
	setStorage,
	removeStorage,
	getStorageJSON,
	setStorageJSON
} from '@/utils/core/storage.js'

function normalizeUserInfo(userInfo, companyInfo) {
	if (!userInfo || typeof userInfo !== 'object') return userInfo || null
	const company = companyInfo || {}
	return {
		...userInfo,
		name: userInfo.name || userInfo.username || userInfo.realname || userInfo.nickname || '',
		companyName: userInfo.companyName || userInfo.company_name || userInfo.company
			|| company.name || company.company_name || ''
	}
}

const storedCompanyInfo = getStorageJSON(STORAGE_KEYS.COMPANY_INFO, null)
const storedUserInfo = getStorageJSON(STORAGE_KEYS.USER_INFO, null)

const state = reactive({
	token: getStorage(STORAGE_KEYS.TOKEN, ''),
	userInfo: storedUserInfo ? normalizeUserInfo(storedUserInfo, storedCompanyInfo) : null,
	companyInfo: storedCompanyInfo,
	companyId: getStorage(STORAGE_KEYS.COMPANY_ID, ''),
	avatarUrl: getStorage(STORAGE_KEYS.AVATAR_URL, '')
})

function persistAuth() {
	if (state.token) {
		setStorage(STORAGE_KEYS.TOKEN, state.token)
	} else {
		removeStorage(STORAGE_KEYS.TOKEN)
	}

	if (state.userInfo) {
		setStorageJSON(STORAGE_KEYS.USER_INFO, state.userInfo)
	} else {
		removeStorage(STORAGE_KEYS.USER_INFO)
	}

	if (state.companyInfo) {
		setStorageJSON(STORAGE_KEYS.COMPANY_INFO, state.companyInfo)
	} else {
		removeStorage(STORAGE_KEYS.COMPANY_INFO)
	}

	if (state.companyId) {
		setStorage(STORAGE_KEYS.COMPANY_ID, state.companyId)
	} else {
		removeStorage(STORAGE_KEYS.COMPANY_ID)
	}

	if (state.avatarUrl) {
		setStorage(STORAGE_KEYS.AVATAR_URL, state.avatarUrl)
	} else {
		removeStorage(STORAGE_KEYS.AVATAR_URL)
	}
}

export function useUserStore() {
	return {
		state,

		get token() {
			return state.token
		},
		get userInfo() {
			return state.userInfo
		},
		get companyInfo() {
			return state.companyInfo
		},
		get companyId() {
			return state.companyId
		},
		get avatarUrl() {
			return state.avatarUrl
		},
		get isLoggedIn() {
			return !!state.token
		},

		setToken(token) {
			state.token = token || ''
			persistAuth()
		},

		setUserInfo(userInfo) {
			state.userInfo = userInfo ? normalizeUserInfo(userInfo, state.companyInfo) : null
			persistAuth()
		},

		setCompanyInfo(companyInfo) {
			state.companyInfo = companyInfo || null
			persistAuth()
		},

		setCompanyId(companyId) {
			state.companyId = companyId ? String(companyId) : ''
			persistAuth()
		},

		setAvatarUrl(avatarUrl) {
			state.avatarUrl = avatarUrl ? String(avatarUrl) : ''
			persistAuth()
		},

		setAuthSession({ token, userInfo, companyInfo, companyId } = {}) {
			if (token !== undefined) state.token = token || ''
			if (companyInfo !== undefined) state.companyInfo = companyInfo || null
			if (companyId !== undefined) state.companyId = companyId ? String(companyId) : ''
			if (userInfo !== undefined) {
				state.userInfo = userInfo ? normalizeUserInfo(userInfo, state.companyInfo) : null
			}
			persistAuth()
		},

		clearAuth() {
			state.token = ''
			state.userInfo = null
			state.avatarUrl = ''
			removeStorage(STORAGE_KEYS.TOKEN)
			removeStorage(STORAGE_KEYS.USER_INFO)
			removeStorage(STORAGE_KEYS.AVATAR_URL)
		},

		clearAll() {
			state.token = ''
			state.userInfo = null
			state.companyInfo = null
			state.companyId = ''
			state.avatarUrl = ''
			removeStorage(STORAGE_KEYS.TOKEN)
			removeStorage(STORAGE_KEYS.USER_INFO)
			removeStorage(STORAGE_KEYS.COMPANY_INFO)
			removeStorage(STORAGE_KEYS.COMPANY_ID)
			removeStorage(STORAGE_KEYS.AVATAR_URL)
		}
	}
}
