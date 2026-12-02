#!/bin/bash
# 为站内信订阅用户确保 Mosquitto dynsec 客户端 + 仅本人主题 ACL。
# 用法: dynsec_ensure_subscriber.sh <adminid> <password>
# 仅允许 [A-Za-z0-9_-] 的 adminid；由 sudoers 限制为 apache/php-fpm 可调用。
set -euo pipefail

adminid="${1:-}"
password="${2:-}"
if [[ ! "$adminid" =~ ^[A-Za-z0-9_-]+$ ]]; then
  echo "invalid_adminid" >&2
  exit 2
fi
if [[ -z "$password" || ${#password} -lt 16 ]]; then
  echo "invalid_password" >&2
  exit 2
fi

SETTINGS="/alidata/www/crontab/mqtt/settings.php"
if [[ ! -f "$SETTINGS" ]]; then
  echo "settings_missing" >&2
  exit 3
fi

# 从 settings.php 读取 dynsec 管理员（不打印）
eval "$(/usr/local/php8.2/bin/php -r '
$c = include "/alidata/www/crontab/mqtt/settings.php";
if (!is_array($c)) exit(1);
$u = isset($c["dynsec_admin_user"]) ? $c["dynsec_admin_user"] : "crontab_dynsec_admin";
$p = isset($c["dynsec_admin_password"]) ? $c["dynsec_admin_password"] : "";
$sock = isset($c["dynsec_socket"]) ? $c["dynsec_socket"] : "";
echo "DYN_USER=" . escapeshellarg($u) . "\n";
echo "DYN_PASS=" . escapeshellarg($p) . "\n";
echo "DYN_SOCK=" . escapeshellarg($sock) . "\n";
')"

if [[ -z "${DYN_PASS}" ]]; then
  echo "dynsec_admin_missing" >&2
  exit 3
fi

CTRL=(mosquitto_ctrl)
if [[ -n "${DYN_SOCK}" ]]; then
  CTRL=(mosquitto_ctrl -u "$DYN_USER" -P "$DYN_PASS" -s "$DYN_SOCK")
else
  # 本机 TCP；须 allow 本机用 admin 连接（listener 1883）
  CTRL=(mosquitto_ctrl -h 127.0.0.1 -p 1883 -u "$DYN_USER" -P "$DYN_PASS")
fi

username="sub_${adminid}"
role="role_sub_${adminid}"
topic="admin/push/${adminid}"

# 角色：可订可收本人主题；显式禁止发布（勿依赖 defaultACL，部分版本对有 role 的客户端不回落 default）
"${CTRL[@]}" dynsec createRole "$role" 2>/dev/null || true
"${CTRL[@]}" dynsec addRoleACL "$role" subscribeLiteral "$topic" allow 2>/dev/null || true
"${CTRL[@]}" dynsec addRoleACL "$role" unsubscribeLiteral "$topic" allow 2>/dev/null || true
"${CTRL[@]}" dynsec addRoleACL "$role" publishClientReceive "$topic" allow 2>/dev/null || true
"${CTRL[@]}" dynsec addRoleACL "$role" publishClientSend "#" deny 2>/dev/null || true

# -p 必须带上，否则 createClient 会交互式要密码并卡住
"${CTRL[@]}" dynsec createClient "$username" -p "$password" 2>/dev/null || true
"${CTRL[@]}" dynsec setClientPassword "$username" "$password"
"${CTRL[@]}" dynsec addClientRole "$username" "$role" 2>/dev/null || true

echo "ok ${username}"
