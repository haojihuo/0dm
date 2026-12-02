# 站内信 MQTT Broker 鉴权（crontab）

## 目标

- **发布账号**仅服务端使用（`publisher_*`），可向 `admin/push/#` 发布，默认不可订阅。
- 现网前端仍用静态账号 `diandianjfb` 订阅 `admin/push/<adminid>`。该账号只允许订阅和接收，不允许发布。在前端改为登录后调用 `Api.mymqtttoken` 之前，不要删除它。
- 新接入改为 `Api.mymqtttoken`，只能订阅返回的 `admin/push/{自己的 adminid}`，不能发布。

## 推荐（本机 Mosquitto 2.0）：dynamic security

服务器已带 `/usr/lib64/mosquitto_dynamic_security.so`。

```bash
# root 一次性初始化（会重启 mosquitto、写 settings.php、配置 sudoers）
bash /alidata/www/crontab/mqtt/broker/bootstrap_dynsec.sh
```

效果：

1. 启用 dynsec，去掉 `password_file`
2. 创建 `mqtt_publisher`（只写 `admin/push/#`）
3. 保留 `diandianjfb`（只订不发）。初始化脚本不再删除它
4. `Api.mymqtttoken` 经 `dynsec_ensure_subscriber.sh` 为每个用户创建 `sub_{adminid}`，ACL 仅本人主题，并拒绝发布
5. apache 可通过 sudo 调用 ensure 脚本

配置片段见 `mosquitto.conf.snippet`。

## 备选：mosquitto-go-auth + JWT / HTTP

见 `go-auth-jwt.conf.example`。将 `settings.php` 的 `auth_backend` 设为 `jwt`。

## 与前端约定

| 字段 | 含义 |
| --- | --- |
| `url` | 如 `wss://crontab.jdyclouds.com/mqtt` |
| `username` | `sub_{adminid}` |
| `password` | Broker 口令（dynsec 随机口令；jwt 模式下为 JWT） |
| `topic` | 仅此一个，禁止 `#` 通配 |
| `expiresin` | 秒。过期前重新调用 `Api.mymqtttoken` |
