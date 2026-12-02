# 津点云平台（AI 版）整套代码快照

2026-12-02 整理。把几处分开存放的代码按目录收在一个仓库里，方便整体查看和交接。这是一份**快照**，不是日常开发的主仓库：各部分的开发仍在各自原来的仓库里进行。

## 目录

| 目录 | 内容 | 来源和版本 |
|---|---|---|
| `platform/` | 第二套实例（5174）的全部自有部分：安装和更新脚本（`server/`）、对上游的叠加改动（`overlay/`）、AI 服务、问卷、身份桥、在线文档等自有微服务、部署文档 | 码云 `jdy_ddjfb/jindianyunpingtaiaiban`，`master` @ `880851f` |
| `miniapp/` | 小程序（uni-app） | 码云 `jdy_ddjfb/jdypt-aimini`，`master` @ `2917090` |
| `upstream/newcube/` | 平台后端本体：网关 + 各微服务 | 码云 `jdy_ddjfb/newcube`，`master` @ `1e642d2`（2026-11-10） |
| `upstream/vueweb/` | 平台 PC 前端 | 码云 `jdy_ddjfb/vueweb`，`master` @ `6840fec`（2026-11-11） |
| `upstream/crontab/` | 消息中心 / 定时任务 | 码云 `jdy_ddjfb/crontab`，`master` @ `d736756`（2026-11-12） |
| `upstream/qrstudio/` | 二维码服务（Java） | 码云 `jdy_ddjfb/qrstudio`，`main` @ `bc9fb16`（2026-11-03） |
| `docs/iot/` | 物联网项目接入津点云的对接规范，和它依据的五份代码调研（`research/`） | 2026-12-02 |

每个目录的内容和来源仓库在上述版本的文件逐一相同，没有改动、没有删减。

## 从哪看起

- 整套怎么装：`platform/部署文档.md`（三台机器的分工、互通、每台怎么装、账号和权限、没验证过的清单）。
- 测试机现状和日常操作：`platform/README.md`。
- 小程序：`miniapp/README.md`。
- 物联网对接：`docs/iot/物联网项目接入津点云对接规范.md`。

## 注意

- **安装脚本不从这个仓库取代码。** `platform/server/` 里的脚本按 `platform/部署文档.md` 的写法从码云克隆平台本体和 `platform` 自己。`upstream/` 只是当天的拷贝，会比码云旧。
- `upstream/` 是平台本体的代码，由另外的同事在码云上维护；`platform/overlay/` 是叠加在它上面的改动，由安装和更新脚本打上去，不直接改 `upstream/` 里的文件。
- 各服务的 `.env`、`vendor`、`node_modules`、构建产物、运行时数据都不在仓库里（`upstream/newcube` 自带的 `vendor` 除外，那是上游仓库本来就提交了的）。
- `platform/README.md` 里有测试机的演示账号和口令；`upstream/` 里有上游代码自带的几处写在文件里的配置和凭据（如 `upstream/crontab/static/js/oss.js`、`upstream/newcube/services/datafactory-service/.env_bak`、`upstream/vueweb/.env*`）。**这个仓库请保持私有。**
- `docs/iot/research/` 里的行号对应的是上表的版本；其中引用的本机路径（`jdy2\…` = `platform/…`，`repos\newcube\…` = `upstream/newcube/…`）在这个仓库里要换成对应目录。
