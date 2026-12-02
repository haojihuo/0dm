// 命令行构建入口：不用 HBuilderX 也能出微信小程序的包。
//   npm run build:mp   → <仓库>/unpackage/dist/build/mp-weixin（用微信开发者工具导入这个目录）
//   npm run dev:mp     → <仓库>/unpackage/dist/dev/mp-weixin（边改边编译）
// 源码就是仓库根目录（UNI_INPUT_DIR），这个 cli 目录只放构建依赖。
// 构建前可以设的环境变量：
//   MP_API_ORIGIN   小程序连哪个后端，如 https://ai.example.com（正式环境必须设；没设连的是测试环境）
//   MP_APPID        换一个小程序发布时填它的 AppID（没设用 manifest.json 里的）
//   UNI_OUTPUT_DIR  换输出目录
import { spawnSync } from 'node:child_process'
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const here = path.dirname(fileURLToPath(import.meta.url))
const repo = path.resolve(here, '..')
const args = process.argv.slice(2)
const isBuild = args[0] === 'build'
const platformAt = args.indexOf('-p')
const platform = platformAt >= 0 && args[platformAt + 1] ? args[platformAt + 1] : 'mp-weixin'

const env = { ...process.env }
env.UNI_INPUT_DIR = env.UNI_INPUT_DIR || repo
env.UNI_OUTPUT_DIR = env.UNI_OUTPUT_DIR || path.join(repo, 'unpackage', 'dist', isBuild ? 'build' : 'dev', platform)

const bin = path.join(here, 'node_modules', '@dcloudio', 'vite-plugin-uni', 'bin', 'uni.js')
if (!existsSync(bin)) {
	console.error('还没装依赖：先在 cli 目录下执行 npm ci')
	process.exit(1)
}
const appid = String(env.MP_APPID || '').trim()
if (appid && !/^wx[0-9a-f]{16}$/.test(appid)) {
	console.error(`MP_APPID 不像小程序的 AppID（wx 加 16 位）：${appid}`)
	process.exit(1)
}
console.log(`源码 ${env.UNI_INPUT_DIR}\n输出 ${env.UNI_OUTPUT_DIR}`)
console.log(`后端 ${env.MP_API_ORIGIN || '（没设 MP_API_ORIGIN，用 utils/core/config.js 里的默认地址：测试环境）'}`)
const result = spawnSync(process.execPath, [bin, ...args], { stdio: 'inherit', cwd: here, env })
if (result.status === 0 && isBuild && appid && platform === 'mp-weixin') {
	// 换一个小程序发布：manifest.json 里的 AppID 不动，只改输出目录里的 project.config.json
	const file = path.join(env.UNI_OUTPUT_DIR, 'project.config.json')
	const conf = JSON.parse(readFileSync(file, 'utf8'))
	conf.appid = appid
	writeFileSync(file, JSON.stringify(conf, null, 2))
	console.log(`AppID 已换成 ${appid}（${file}）`)
}
process.exit(result.status ?? 1)
