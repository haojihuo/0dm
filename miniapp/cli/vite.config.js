import { defineConfig } from 'vite'
import uni from '@dcloudio/vite-plugin-uni'

// 小程序连哪个后端：构建前设环境变量 MP_API_ORIGIN（如 https://ai.example.com，不带结尾的斜杠）。
// 没设就用 utils/core/config.js 里写的默认地址（测试环境）。
const origin = String(process.env.MP_API_ORIGIN || '').trim().replace(/\/+$/, '')
if (origin && !/^https:\/\/[^/\s]+$/.test(origin)) {
  throw new Error(`MP_API_ORIGIN 要写成 https://域名 的样子（现在是 ${origin}）；微信只让小程序连 https 的合法域名`)
}

export default defineConfig({
  plugins: [uni()],
  define: {
    __MP_API_ORIGIN__: JSON.stringify(origin)
  }
})
