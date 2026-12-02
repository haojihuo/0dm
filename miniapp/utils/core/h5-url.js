/** H5 部署路径（如 /m），根目录部署时为空字符串 */
export function getH5DeployPath() {
	// #ifdef H5
	if (typeof window === 'undefined' || !window.location) return ''

	let pathname = window.location.pathname || '/'
	pathname = pathname.replace(/index\.html$/i, '')

	if (pathname.endsWith('/') && pathname.length > 1) {
		pathname = pathname.slice(0, -1)
	}

	if (pathname === '/' || pathname === '') return ''
	return pathname
	// #endif
	return ''
}

/** URL 是否含微信 OAuth 回调 code */
export function hasOAuthCodeInUrl() {
	// #ifdef H5
	if (typeof window !== 'undefined' && window.location) {
		const search = new URLSearchParams(window.location.search || '')
		if (search.get('code')) return true

		const hash = window.location.hash || ''
		const qIndex = hash.indexOf('?')
		if (qIndex >= 0) {
			const hashParams = new URLSearchParams(hash.slice(qIndex + 1))
			if (hashParams.get('code')) return true
		}
	}
	// #endif
	return false
}

/**
 * 生成微信 OAuth redirect_uri（含部署子目录与 cid）
 * 例：https://cloud.jdyclouds.com/m/?cid=2#/pages/login/wechat-callback
 */
export function buildWechatOAuthRedirectUri(companyId = '') {
	// #ifdef H5
	if (typeof window === 'undefined' || !window.location) return ''

	const origin = window.location.origin
	const deployPath = getH5DeployPath()
	const base = deployPath ? `${origin}${deployPath}/` : `${origin}/`
	const cidQuery = companyId ? `?cid=${encodeURIComponent(String(companyId))}` : ''
	return `${base}${cidQuery}#/pages/login/wechat-callback`
	// #endif
	return ''
}
