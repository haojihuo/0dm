# MQTT 站内信鉴权：其它项目改造方案

本仓（crontab）已提供：

- 服务端仅用 `publisher_*` 发布（`mqtt/settings.php`）
- `Api.mymqtttoken`：登录后签发本人短期订阅凭证
- `Api.mqttauthcheck`：Broker HTTP 鉴权回调（`X-Mqtt-Auth-Key`）
- Broker 配置示例：`mqtt/broker/`

以下项目需配合修改后，越权订阅/伪造发布才会在正式环境闭环。

---

## 1. vueweb（必改）

仓库：https://gitee.com/jdy_ddjfb/vueweb  
协作：volta（huangzifanhong）

### 删除

- 构建环境变量 `VITE_MQTT_USERNAME` / `VITE_MQTT_PASSWORD`（及任何打进 `import.meta.env` 的 MQTT 口令）
- 源码/配置里写死的全站 MQTT 账号
- 对 `admin/push/#` 或非本人 `admin/push/{id}` 的订阅

### 改为

1. 用户登录成功后（已有云平台 Bearer）请求：

```http
POST https://crontab.jdyclouds.com/web/Api.mymqtttoken
Authorization: Bearer <登录 token>
Content-Type: application/json
{}
```

2. 使用返回字段连接：

| 字段 | 用途 |
| --- | --- |
| `url` | MQTT over WebSocket，如 `wss://crontab.jdyclouds.com/mqtt` |
| `username` | `sub_{adminid}`，adminid 由服务端从登录用户决定 |
| `password` | MQTT password。只能订阅，不能发布 |
| `topic` | **只**订阅这一条 |
| `expiresin` | 秒。到期前重新调接口，退出后断开 |

3. 连接选项：`clean=true`；禁止 publish（即使客户端误调，Broker 也应拒绝）。
4. Token 过期或 401：重新 `mymqtttoken`，不要回退到静态口令。
5. 重新构建并发布，确认线上 `assets/index-*.js` 中不再出现 mqtt 明文口令。

### 验收

- 公开 JS 搜不到用户名/口令
- 用返回凭证只能收到本人推送
- 改 topic 为他人 id 或 `#` → Broker 拒绝
- 用订阅凭证 publish → 拒绝

---

## 2. Mosquitto / 运维（必改）

机器：crontab 站内信 Broker（与 newcube Compose Mosquitto **不是**同一套）。

### 本机推荐（已提供脚本）

Mosquitto 2.0 自带 **dynamic security**，无需另装 go-auth：

```bash
bash /alidata/www/crontab/mqtt/broker/bootstrap_dynsec.sh
```

会：启用 dynsec、创建只写 `mqtt_publisher`、废弃旧共享账号、更新 `settings.php`、配置 `dynsec_ensure_subscriber.sh` 的 sudo。

`Api.mymqtttoken` 会为 `sub_{adminid}` 写入「仅本人主题、禁止发布」的 ACL。

### 备选

- JWT / HTTP：`mqtt/broker/go-auth-jwt.conf.example` + `Api.mqttauthcheck`
- 过渡 ACL：`acl.example`（共享只读仍不能隔离用户，勿当正式修复）

---

## 3. vue_uniapp / vue_uniapp_dist（若连站内信则必改）

若 H5/App 也使用同一套 `VITE_MQTT_*` 或共享口令连 `wss://crontab.jdyclouds.com/mqtt`：

- 与 vueweb **相同改造**：删静态口令，改调 `Api.mymqtttoken`
- 单独发版；只改 PC 不够

若移动端站内信只走 HTTP 收件箱接口、不连 MQTT，可不动。

---

## 4. newcube（通常不改）

表单/审批事件使用 **newcube 自有 Mosquitto**，与 crontab 站内信 Broker 隔离。

仅当误用 crontab 共享账号或混用主题时才需要排查；本缺陷主路径不在 newcube。

---

## 建议落地顺序

1. 服务器配置 `mqtt/settings.php`（publisher + jwt_secret + broker_auth_key）
2. Broker 上 JWT/HTTP 鉴权并重载
3. 发布 crontab（本仓已含接口）
4. 发布 vueweb（去静态口令）
5. 有 MQTT 的移动端同步发版
6. 删除旧共享账号，抽查公开 JS 与跨用户 sub/pub
