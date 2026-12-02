#!/bin/bash
# 一次性：初始化 dynsec、创建只写发布账号、切换 mosquitto 配置、废弃旧 passwd 账号。
# 在服务器以 root 执行。会更新 /alidata/www/crontab/mqtt/settings.php 中的 publisher/dynsec 口令。
set -euo pipefail

ROOT=/alidata/www/crontab
SETTINGS="$ROOT/mqtt/settings.php"
CONF=/etc/mosquitto/mosquitto.conf
PASSWD=/etc/mosquitto/passwd
DYN_JSON=/var/lib/mosquitto/dynamic-security.json
BACKUP_DIR=/root/mosquitto-backup-$(date +%Y%m%d%H%M%S)
PLUGIN=/usr/lib64/mosquitto_dynamic_security.so

mkdir -p "$BACKUP_DIR"
cp -a "$CONF" "$BACKUP_DIR/"
[[ -f "$PASSWD" ]] && cp -a "$PASSWD" "$BACKUP_DIR/"
[[ -f "$SETTINGS" ]] && cp -a "$SETTINGS" "$BACKUP_DIR/"
[[ -f "$DYN_JSON" ]] && cp -a "$DYN_JSON" "$BACKUP_DIR/"
echo "backup=$BACKUP_DIR"

if [[ ! -f "$PLUGIN" ]]; then
  echo "plugin_missing: $PLUGIN" >&2
  exit 1
fi

# 生成口令（不 echo）
PUB_USER=mqtt_publisher
PUB_PASS="$(openssl rand -hex 24)"
DYN_ADMIN=crontab_dynsec_admin
DYN_PASS="$(openssl rand -hex 24)"
JWT="$(openssl rand -hex 32)"
BROKER_KEY="$(openssl rand -hex 24)"

# 确保数据目录存在
mkdir -p /var/lib/mosquitto
chown mosquitto:mosquitto /var/lib/mosquitto
chmod 755 /var/lib/mosquitto

# 若 dynsec json 不存在则 init（需在启用 plugin 前或重启前准备好）
if [[ ! -f "$DYN_JSON" ]]; then
  mosquitto_ctrl dynsec init "$DYN_JSON" "$DYN_ADMIN" "$DYN_PASS"
  chown mosquitto:mosquitto "$DYN_JSON"
  chmod 640 "$DYN_JSON"
  echo "dynsec_json_initialized"
else
  echo "dynsec_json_exists"
fi

# 先只绑本机，避免旧客户端重连风暴卡住 mosquitto_ctrl
cat > "$CONF" <<EOF
# Managed by crontab mqtt/broker/bootstrap_dynsec.sh — backup in $BACKUP_DIR
listener 1883 127.0.0.1
allow_anonymous false
plugin $PLUGIN
plugin_opt_config_file $DYN_JSON

listener 8083 127.0.0.1
protocol websockets
EOF

systemctl restart mosquitto
sleep 1
systemctl is-active mosquitto

CTRL=(mosquitto_ctrl -h 127.0.0.1 -p 1883 -u "$DYN_ADMIN" -P "$DYN_PASS")

# 若 json 已存在且 admin 口令不是刚 init 的，尝试用 settings 里旧口令
if ! "${CTRL[@]}" dynsec listClients >/dev/null 2>&1; then
  OLD_ADMIN=$(/usr/local/php8.2/bin/php -r '$c=@include "'"$SETTINGS"'"; echo is_array($c)&&isset($c["dynsec_admin_user"])?$c["dynsec_admin_user"]:"";')
  OLD_PASS=$(/usr/local/php8.2/bin/php -r '$c=@include "'"$SETTINGS"'"; echo is_array($c)&&isset($c["dynsec_admin_password"])?$c["dynsec_admin_password"]:"";')
  if [[ -n "$OLD_ADMIN" && -n "$OLD_PASS" ]]; then
    CTRL=(mosquitto_ctrl -h 127.0.0.1 -p 1883 -u "$OLD_ADMIN" -P "$OLD_PASS")
    DYN_ADMIN="$OLD_ADMIN"
    DYN_PASS="$OLD_PASS"
  fi
fi

"${CTRL[@]}" dynsec listClients >/dev/null

# 发布角色 + 客户端（-p 必须带上，否则 createClient 会交互式要密码并卡住）
"${CTRL[@]}" dynsec createRole role_publisher 2>/dev/null || true
"${CTRL[@]}" dynsec addRoleACL role_publisher publishClientSend admin/push/# allow 2>/dev/null || true
"${CTRL[@]}" dynsec addRoleACL role_publisher subscribeLiteral admin/push/# deny 2>/dev/null || true
"${CTRL[@]}" dynsec createClient "$PUB_USER" -p "$PUB_PASS" 2>/dev/null || true
"${CTRL[@]}" dynsec setClientPassword "$PUB_USER" "$PUB_PASS"
"${CTRL[@]}" dynsec addClientRole "$PUB_USER" role_publisher 2>/dev/null || true

# 前端构建仍用静态账号 diandianjfb 订阅 admin/push/<adminid>（只订不发）。
# 在前端改为 Api.mqttsubscribeauth 之前，不要 disable/delete 该客户端。

# 恢复对外监听
cat > "$CONF" <<EOF
# Managed by crontab mqtt/broker/bootstrap_dynsec.sh — backup in $BACKUP_DIR
listener 1883 0.0.0.0
allow_anonymous false
plugin $PLUGIN
plugin_opt_config_file $DYN_JSON

listener 8083 127.0.0.1
protocol websockets
EOF
systemctl restart mosquitto
sleep 1
systemctl is-active mosquitto

# 废弃 password_file：已从 conf 移除；passwd 改名保留审计
if [[ -f "$PASSWD" ]]; then
  mv -f "$PASSWD" "$BACKUP_DIR/passwd.disabled"
fi

# 写 settings.php
/usr/local/php8.2/bin/php -r '
$settingsPath = "'"$SETTINGS"'";
$old = is_file($settingsPath) ? include $settingsPath : [];
if (!is_array($old)) $old = [];
$cfg = array_merge($old, [
  "server" => "127.0.0.1",
  "port" => 1883,
  "ws_url" => "wss://crontab.jdyclouds.com/mqtt",
  "publisher_username" => "'"$PUB_USER"'",
  "publisher_password" => "'"$PUB_PASS"'",
  "username" => "'"$PUB_USER"'",
  "password" => "'"$PUB_PASS"'",
  "jwt_secret" => (empty($old["jwt_secret"]) || strpos((string)$old["jwt_secret"], "change_me") === 0) ? "'"$JWT"'" : $old["jwt_secret"],
  "jwt_ttl" => 3600,
  "broker_auth_key" => (empty($old["broker_auth_key"]) || strpos((string)$old["broker_auth_key"], "change_me") === 0) ? "'"$BROKER_KEY"'" : $old["broker_auth_key"],
  "topic_prefix" => "admin/push",
  "publisher_can_subscribe" => false,
  "auth_backend" => "dynsec",
  "dynsec_admin_user" => "'"$DYN_ADMIN"'",
  "dynsec_admin_password" => "'"$DYN_PASS"'",
]);
file_put_contents($settingsPath, "<?php\nreturn " . var_export($cfg, true) . ";\n");
chmod($settingsPath, 0640);
echo "settings_updated\n";
'

# sudoers：php-fpm(apache) 可调用 ensure 脚本
SUDOERS=/etc/sudoers.d/crontab-mqtt-dynsec
cat > "$SUDOERS" <<EOF
apache ALL=(root) NOPASSWD: $ROOT/mqtt/dynsec_ensure_subscriber.sh
EOF
chmod 440 "$SUDOERS"
visudo -cf "$SUDOERS"

chmod 755 "$ROOT/mqtt/dynsec_ensure_subscriber.sh"
chmod 755 "$ROOT/mqtt/broker/bootstrap_dynsec.sh"

# php-fpm 以 apache 执行 publish.php，须能读取配置（0640，不交给其他用户）
if getent group apache >/dev/null 2>&1; then
  chgrp apache "$SETTINGS" "$ROOT/mqtt/config.php" 2>/dev/null || chgrp apache "$SETTINGS"
  chmod 640 "$SETTINGS" "$ROOT/mqtt/config.php" 2>/dev/null || chmod 640 "$SETTINGS"
fi

# 冒烟：发布账号可连
/usr/local/php8.2/bin/php -r '
require "'"$ROOT"'/mqtt/config.php";
$m = createMqttClient("smoke", "publisher");
echo $m ? "publisher_connect_ok\n" : "publisher_connect_fail\n";
if ($m) { $m->close(); }
'

echo "bootstrap_done"
echo "note: 发布账号仅服务端；diandianjfb 若仍被前端使用则保持只订不发，勿删除"
