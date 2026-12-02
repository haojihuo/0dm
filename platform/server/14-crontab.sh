#!/usr/bin/env bash
# 14：消息中心 / 定时任务服务 crontab（Gitee jdy_ddjfb/crontab，PHP 8 + H2O）第二套实例
#     —— /opt/jdy2/crontab（git，origin=gitee master）、库 jdy2_crontab、池 jdy2-crontab、127.0.0.1:9217；
#        站内信 MQTT 用独立 Mosquitto（jdy2-mosquitto.service，127.0.0.1:9219 mqtt / 9220 websockets）；
#        5174 站点 `location ^~ /crontab/` 去前缀反代到 9217，`location = /crontab-mqtt` 反代到 9220。
#     上游代码写死了现网地址（mp.jdyclouds.com / cloud / crontab.jdyclouds.com）、租户库名 company_{cid}、/alidata 路径、
#     以及「把生成的 cron 直接 cp 到 /var/spool/cron/root」。这些都不能原样跑在本机：
#       · 每次 `reset --hard origin/master` 后由本脚本的 patch_upstream 用精确字符串替换重打（数量不符即 die）；
#       · 生成的 cron 文件只装进专用用户 jdy2cron 的 crontab（root 的 /var/spool/cron/root 一个字节不碰），
#         由 /etc/cron.d/jdy2-crontab-sync 每分钟以 root 跑 crontab-sync.sh 同步。
#     幂等，可反复跑；带 --update 时先 fetch + reset 再重打补丁。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export HOME=/root

CT_ROOT=$JDY2_ROOT/crontab
CT_PORT=${JDY2_CRONTAB_PORT:-9217}
MQ_PORT=${JDY2_MQTT_PORT:-9219}
MQ_WS_PORT=${JDY2_MQTT_WS_PORT:-9220}
CT_DB=${DB_PREFIX}crontab
CT_NAME=crontab
CT_USER=jdy2cron
CT_BRANCH=master
CT_URL=https://gitee.com/jdy_ddjfb/crontab.git
CT_SERVER_IP=$PUBLIC_HOST                       # serverip.s_title（生成 cron 文件的键）
CT_CRON_FILE="$CT_ROOT/crontab/${CT_SERVER_IP//./}.cron"
GW_INTERNAL="http://127.0.0.1:$GW_PORT"         # 代替 https://mp.jdyclouds.com（鉴权 auth/me、客户 / 成员、微信推送）
guard_path "$CT_ROOT"; guard_db "$CT_DB"
[[ -f "$JDY2_GIT_CRED" ]] || die "缺 $JDY2_GIT_CRED"

# ---- 0. jdy2.conf：端口 + MQTT 口令 ---------------------------------------------------
grep -qE '^JDY2_CRONTAB_PORT=' "$JDY2_CONF" || printf 'JDY2_CRONTAB_PORT=%s\n' "$CT_PORT" >> "$JDY2_CONF"
grep -qE '^JDY2_MQTT_PORT=' "$JDY2_CONF" || printf 'JDY2_MQTT_PORT=%s\n' "$MQ_PORT" >> "$JDY2_CONF"
grep -qE '^JDY2_MQTT_WS_PORT=' "$JDY2_CONF" || printf 'JDY2_MQTT_WS_PORT=%s\n' "$MQ_WS_PORT" >> "$JDY2_CONF"
grep -qE '^JDY2_MQTT_USER=' "$JDY2_CONF" || printf 'JDY2_MQTT_USER=%s\n' "jdy2mq" >> "$JDY2_CONF"
grep -qE '^JDY2_MQTT_PASS=' "$JDY2_CONF" || printf 'JDY2_MQTT_PASS=%s\n' "$(tr -dc 'A-Za-z0-9' </dev/urandom | head -c 28)" >> "$JDY2_CONF"
# 读写分账号：jdy2mq 只订阅（密码会打进 PC 前端 bundle，等于公开）；jdy2mqpub 只发布（只有 crontab 的 mqtt/config.php 知道）
grep -qE '^JDY2_MQTT_PUB_USER=' "$JDY2_CONF" || printf 'JDY2_MQTT_PUB_USER=%s\n' "jdy2mqpub" >> "$JDY2_CONF"
grep -qE '^JDY2_MQTT_PUB_PASS=' "$JDY2_CONF" || printf 'JDY2_MQTT_PUB_PASS=%s\n' "$(tr -dc 'A-Za-z0-9' </dev/urandom | head -c 28)" >> "$JDY2_CONF"
chmod 600 "$JDY2_CONF"
load_conf

# ---- 1. 代码：clone / fetch + reset --hard ------------------------------------------------
GITC=(-c "credential.helper=store --file $JDY2_GIT_CRED" -c core.quotepath=false)
if [[ -d "$CT_ROOT/.git" ]]; then
  if [[ "${1:-}" == "--update" ]]; then
    log "fetch $CT_ROOT"
    git -C "$CT_ROOT" "${GITC[@]}" fetch --depth 50 origin "$CT_BRANCH"
    git -C "$CT_ROOT" reset -q --hard "origin/$CT_BRANCH"
  fi
else
  log "clone $CT_URL → $CT_ROOT"
  git "${GITC[@]}" clone --depth 50 --branch "$CT_BRANCH" "$CT_URL" "$CT_ROOT"
  git -C "$CT_ROOT" config credential.helper "store --file $JDY2_GIT_CRED"
  git -C "$CT_ROOT" config core.quotepath false
  git -C "$CT_ROOT" config core.fileMode false
  git -C "$CT_ROOT" reset -q --hard "origin/$CT_BRANCH"
fi
log "HEAD=$(git -C "$CT_ROOT" rev-parse --short HEAD)  origin/$CT_BRANCH=$(git -C "$CT_ROOT" rev-parse --short "origin/$CT_BRANCH")  dirty(补丁前)=$(git -C "$CT_ROOT" status --porcelain | wc -l)"
[[ -d "$CT_ROOT/vendor/ybluesky/h2o" ]] || die "仓库里没有 vendor/ybluesky/h2o（上游应已提交 vendor）"

# ---- 2. 补丁（精确字符串替换；每处先数数，数量不符即 die）-----------------------------
# 只在工作区干净（刚 reset）时打；已经打过（dirty）就校验一遍结果
patch_one() {   # <file> <expect_count> <from> <to>
  local f="$CT_ROOT/$1" n="$2" from="$3" to="$4" c
  [[ -f "$f" ]] || die "补丁目标不存在：$1"
  c=$(grep -cF -- "$from" "$f" || true)
  if (( c == 0 )); then
    grep -qF -- "$to" "$f" && return 0      # 已打过
    die "补丁锚点失踪：$1 里找不到「$from」（上游改了？）"
  fi
  (( c == n )) || die "补丁锚点数量不符：$1「$from」期望 $n 处，实际 $c 处"
  local esc_from esc_to
  esc_from=$(printf '%s' "$from" | sed 's/[][\.*^$~\\]/\\&/g')     # BRE 元字符 + 分隔符 ~
  esc_to=$(printf '%s' "$to" | sed 's/[&~\\]/\\&/g')
  sed -i "s~$esc_from~$esc_to~g" "$f"
  grep -qF -- "$to" "$f" || die "补丁写入失败：$1"
}
log "补丁：现网地址 → 本机网关 / 域名；company_ → ${TENANT_PREFIX}；/alidata → $CT_ROOT；cron 不装 root"
# 2.1 云平台 API（鉴权 auth/me、客户 / 成员、表单、微信推送）→ 本机 jdy2 网关
patch_one configs/cli_cloud.php           6 "https://mp.jdyclouds.com" "$GW_INTERNAL"
patch_one configs/cli_filter.php          2 "https://mp.jdyclouds.com" "$GW_INTERNAL"
patch_one configs/cli_weixin.php          3 "https://mp.jdyclouds.com" "$GW_INTERNAL"
patch_one apps/unit/controllers/Api.php   4 "https://mp.jdyclouds.com" "$GW_INTERNAL"
# 2.2 对外地址（消息配图 URL、SSO 域）→ 5174 域名 / 前缀
patch_one configs/common.php 1 "'URL_API' => 'https://crontab.jdyclouds.com/'"  "'URL_API' => '$PUBLIC_BASE/crontab/'"
patch_one configs/common.php 1 "'URL_CLOUD' => 'https://cloud.jdyclouds.com/'" "'URL_CLOUD' => '$PUBLIC_BASE/'"
patch_one configs/common.php 1 "'URL_CUBE' => 'https://cube.jdyclouds.com/'"   "'URL_CUBE' => '$PUBLIC_BASE/'"
patch_one configs/common.php 1 "'dev', //prod:生产环境" "'prod', //prod:生产环境"
patch_one configs/common.php 1 "true, //查看程序执行情况" "false, //查看程序执行情况"
patch_one configs/cli_send.php 1 "'https://crontab.jdyclouds.com/'" "'$PUBLIC_BASE/crontab/'"
# 2.3 租户库名：company_{cid} → jdy2_company_{cid}
patch_one apps/unit/models/Company.php 1 "\$dbname = 'company_' . \$company_id;" "\$dbname = '${TENANT_PREFIX}' . \$company_id;"
patch_one configs/cli_pdo.php          1 "\$dbname = 'company_' . \$cid;"        "\$dbname = '${TENANT_PREFIX}' . \$cid;"
# 2.4 路径 / 本机 IP / PHP
patch_one configs/common.php 1 "'CRONTAB_ROOT' => '/alidata/www/crontab'" "'CRONTAB_ROOT' => '$CT_ROOT'"
patch_one configs/common.php 1 "'DEFAULT_SERVER_IP' => '103.236.97.31'" "'DEFAULT_SERVER_IP' => '$CT_SERVER_IP'"
patch_one apps/unit/models/Timingtask.php 1 "return '103.236.97.31';" "return '$CT_SERVER_IP';"
patch_one configs/common.php 1 "'CRONTAB_LIST_FILE' => '/alidata/www/crontab/crontab/1032369731.cron'" "'CRONTAB_LIST_FILE' => '$CT_CRON_FILE'"
patch_one apps/unit/controllers/Api.php 1 "\$file = '/alidata/www/crontab/crontab/1032369731.cron';" "\$file = '$CT_CRON_FILE';"
patch_one apps/unit/controllers/Api.php 1 "return '/alidata/www/crontab';" "return '$CT_ROOT';"
patch_one apps/unit/models/Timingtask.php 1 ": '/alidata/www/crontab';" ": '$CT_ROOT';"
patch_one configs/cli_pdo.php 1 "return '/usr/local/php8.2/bin/php';" "return '/usr/bin/php';"
# 2.5 不往 root crontab 装：installLocalCrontab 不再 sudo，installcrontab.sh 改成只写「请求同步」标记
patch_one apps/unit/models/Timingtask.php 1 "if (!is_writable('/var/spool/cron/root')) {" "if (false) { // jdy2：cron 由 crontab-sync.sh 装进 $CT_USER 用户，不碰 /var/spool/cron/root"
cat > "$CT_ROOT/installcrontab.sh" <<EOF
#!/bin/bash
# jdy2 版：上游会把 crontab/<ip>.cron 直接 cp 到 /var/spool/cron/root（root 的 crontab）。
# 本机绝不这么做——这里只落一个「请求同步」标记，/etc/cron.d/jdy2-crontab-sync 每分钟由 root 跑
# /opt/jdy2/bin/crontab-sync.sh，把文件装进专用用户 $CT_USER 的 crontab。由 14-crontab.sh 生成，别手改。
set -euo pipefail
name="\${1:-}"
if [[ ! "\$name" =~ ^[0-9]+\.cron\$ ]]; then echo "invalid cron name" >&2; exit 1; fi
root="\$(cd "\$(dirname "\$0")" && pwd)"
[[ -f "\$root/crontab/\$name" ]] || { echo "cron file missing" >&2; exit 1; }
mkdir -p "\$root/runtime"
date '+%F %T' > "\$root/runtime/cron.install-request"
exit 0
EOF
chmod 755 "$CT_ROOT/installcrontab.sh"
log "补丁完成：dirty=$(git -C "$CT_ROOT" status --porcelain | wc -l) 个文件（预期 10：9 个 php + installcrontab.sh）"
for f in configs/common.php configs/cli_cloud.php configs/cli_filter.php configs/cli_weixin.php configs/cli_send.php configs/cli_pdo.php apps/unit/models/Company.php apps/unit/models/Timingtask.php apps/unit/controllers/Api.php web/index.php; do
  php -l "$CT_ROOT/$f" >/dev/null 2>&1 || { php -l "$CT_ROOT/$f"; die "语法错误：$f"; }
done
if grep -rqE "mp\.jdyclouds\.com|/alidata/|103\.236\.97\.31|'company_' \." "$CT_ROOT/configs" "$CT_ROOT/apps" --include='*.php'; then
  grep -rnE "mp\.jdyclouds\.com|/alidata/|103\.236\.97\.31|'company_' \." "$CT_ROOT/configs" "$CT_ROOT/apps" --include='*.php' | grep -v '^\s*\*\|//' | head; warn "以上是残留（若全是注释可忽略）"
fi

# ---- 3. 数据库 + 本地配置文件（gitignore：configs/db.php、mqtt/config.php）--------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$CT_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql_root -e "GRANT ALL ON \`$CT_DB\`.* TO '$DB_USER'@'localhost'; GRANT ALL ON \`$CT_DB\`.* TO '$DB_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" || true
log "库 $CT_DB 就绪（租户表按需建在 ${TENANT_PREFIX}<cid>，jdy2 用户已有 jdy2\\_% 全权）"
cat > "$CT_ROOT/configs/db.php" <<EOF
<?php
// jdy2：由 /opt/jdy2/bin/14-crontab.sh 生成（gitignore）。平台库 $CT_DB；企业库按 cid 用 ${TENANT_PREFIX}{cid}（见补丁）。
return [
	'db' => [
		'host' => '127.0.0.1',
		'username' => '$DB_USER',
		'password' => '$JDY2_DB_PASS',
		'port' => 3306,
		'dbname' => '$CT_DB',
	],
	'company' => [
		'host' => '127.0.0.1',
		'username' => '$DB_USER',
		'password' => '$JDY2_DB_PASS',
		'port' => 3306,
	],
];
EOF
cat > "$CT_ROOT/mqtt/config.php" <<EOF
<?php
// jdy2：由 /opt/jdy2/bin/14-crontab.sh 生成（gitignore）。站内信 MQTT → 本机 jdy2-mosquitto（127.0.0.1:$MQ_PORT），发布专用账号（ACL 只许 write）。
require('phpMQTT.php');

\$mqttConfig = array(
    'server' => '127.0.0.1',
    'port' => $MQ_PORT,
    'username' => '$JDY2_MQTT_PUB_USER',
    'password' => '$JDY2_MQTT_PUB_PASS',
    'topic_prefix' => 'admin/push'
);
EOF
# 上游 config.php.example 里 $mqttConfig 之后还有辅助函数（getAdminTopic / 客户端 ID / 连接），原样接在后面
awk 'f{print} /^\);$/{f=1}' "$CT_ROOT/mqtt/config.php.example" >> "$CT_ROOT/mqtt/config.php"
php -l "$CT_ROOT/mqtt/config.php" >/dev/null 2>&1 || { php -l "$CT_ROOT/mqtt/config.php"; die "mqtt/config.php 语法错误"; }
# 平台库：serverip（生成 cron 文件的服务器清单）—— 表由上游按需建，这里先建好并保证有本机一行
mysql_jdy2 "$CT_DB" <<EOF
CREATE TABLE IF NOT EXISTS serverip(
  \`s_id\` int(11) NOT NULL AUTO_INCREMENT COMMENT '服务器IP表自增ID',
  \`s_title\` varchar(100) DEFAULT NULL COMMENT '服务器IP',
  \`s_php\` varchar(255) DEFAULT NULL COMMENT '调用PHP命令地址',
  \`s_supplier\` varchar(100) DEFAULT NULL COMMENT '所属供应商(阿里云/腾讯云)',
  PRIMARY KEY (\`s_id\`), KEY \`s_title\` (\`s_title\`), KEY \`s_supplier\` (\`s_supplier\`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO serverip (s_title, s_php, s_supplier)
  SELECT '$CT_SERVER_IP', '/usr/bin/php', 'jdy2' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM serverip WHERE s_title='$CT_SERVER_IP');
EOF
log "serverip：$(mysql_jdy2 -N "$CT_DB" -e "select concat(s_title,' → ',s_php) from serverip")"

# ---- 4. 运行用户 / 目录权限 ----------------------------------------------------------------
# jdy2cron 用自己的组，不进 nginx 组：即使有人通过上游漏洞在 cron 里塞了命令，也读不到其它服务 640 root:nginx 的 .env。
# 它需要的只有：读代码（a+rX）、读 db.php / mqtt/config.php（ACL）、写 runtime / upload / crontab（ACL）。
command -v setfacl >/dev/null 2>&1 || dnf install -y -q acl >/dev/null 2>&1 || die "缺 setfacl（acl 包）"
getent group "$CT_USER" >/dev/null || groupadd -r "$CT_USER"
if id "$CT_USER" >/dev/null 2>&1; then
  usermod -g "$CT_USER" -G "" "$CT_USER"
else
  useradd -r -M -s /sbin/nologin -g "$CT_USER" -d "$CT_ROOT" "$CT_USER"
fi
install -d -m 2770 -o "$RUN_USER" -g "$RUN_GROUP" "$CT_ROOT/runtime" "$CT_ROOT/runtime/cloudauth" "$CT_ROOT/upload" "$CT_ROOT/crontab"
chown root:"$RUN_GROUP" "$CT_ROOT/configs/db.php" "$CT_ROOT/mqtt/config.php"; chmod 640 "$CT_ROOT/configs/db.php" "$CT_ROOT/mqtt/config.php"
chmod a+rx "$CT_ROOT"; find "$CT_ROOT" -path "$CT_ROOT/.git" -prune -o -type d -print0 | xargs -0 chmod a+rx; find "$CT_ROOT" -path "$CT_ROOT/.git" -prune -o -type f -print0 | xargs -0 chmod a+r
chmod 640 "$CT_ROOT/configs/db.php" "$CT_ROOT/mqtt/config.php"
chmod 700 "$CT_ROOT/.git"
chmod 2770 "$CT_ROOT/runtime" "$CT_ROOT/runtime/cloudauth" "$CT_ROOT/upload" "$CT_ROOT/crontab"
setfacl -m "u:$CT_USER:r" "$CT_ROOT/configs/db.php" "$CT_ROOT/mqtt/config.php"
setfacl -R -m "u:$CT_USER:rwX" -m "d:u:$CT_USER:rwX" "$CT_ROOT/runtime" "$CT_ROOT/upload" "$CT_ROOT/crontab"
log "用户 $CT_USER：$(id "$CT_USER")；runtime/upload/crontab 2770 + ACL"

# ---- 5. Mosquitto（独立实例 jdy2-mosquitto，不碰默认 mosquitto.service）---------------------
if ! command -v mosquitto >/dev/null 2>&1; then
  log "dnf install mosquitto（EPEL）"
  dnf install -y -q mosquitto >/dev/null 2>&1 || die "mosquitto 安装失败"
fi
systemctl is-enabled mosquitto >/dev/null 2>&1 && warn "系统默认 mosquitto.service 处于 enabled（非本脚本所为，不动）"
MQ_DIR=$JDY2_ROOT/mosquitto; guard_path "$MQ_DIR"
install -d -m 750 -o mosquitto -g mosquitto "$MQ_DIR" "$MQ_DIR/data"
cat > "$MQ_DIR/mosquitto.conf" <<EOF
# jdy2-mosquitto：站内信 MQTT（crontab 发布 admin/push/<user_id>，PC 浏览器经 wss://<域名>/crontab-mqtt 订阅）
# 由 /opt/jdy2/bin/14-crontab.sh 生成，别手改。只监听本机。
per_listener_settings false
allow_anonymous false
password_file $MQ_DIR/passwd
acl_file $MQ_DIR/acl
persistence true
persistence_location $MQ_DIR/data/
log_dest file $JDY2_LOG/mosquitto.log
log_type error
log_type warning
log_type notice
connection_messages true
max_queued_messages 1000
listener $MQ_PORT 127.0.0.1
protocol mqtt
listener $MQ_WS_PORT 127.0.0.1
protocol websockets
EOF
cat > "$MQ_DIR/acl" <<EOF
# jdy2-mosquitto ACL（由 14-crontab.sh 生成）：PC 订阅账号只读 admin/push/#；crontab 发布账号只写。没列出的主题一律拒绝。
user $JDY2_MQTT_USER
topic read admin/push/#

user $JDY2_MQTT_PUB_USER
topic write admin/push/#
EOF
touch "$MQ_DIR/passwd"; chmod 600 "$MQ_DIR/passwd" "$MQ_DIR/acl"; chown mosquitto:mosquitto "$MQ_DIR/passwd" "$MQ_DIR/acl" "$MQ_DIR/mosquitto.conf"
mosquitto_passwd -b "$MQ_DIR/passwd" "$JDY2_MQTT_USER" "$JDY2_MQTT_PASS" 2>/dev/null || die "mosquitto_passwd 失败"
mosquitto_passwd -b "$MQ_DIR/passwd" "$JDY2_MQTT_PUB_USER" "$JDY2_MQTT_PUB_PASS" 2>/dev/null || die "mosquitto_passwd(pub) 失败"
install -d -m 755 "$JDY2_LOG"; touch "$JDY2_LOG/mosquitto.log"; chown mosquitto:mosquitto "$JDY2_LOG/mosquitto.log"
unit=/etc/systemd/system/jdy2-mosquitto.service; guard_path "$unit"
cat > "$unit" <<EOF
[Unit]
Description=jdy2 Mosquitto MQTT broker (5174 站内信，127.0.0.1:$MQ_PORT / ws $MQ_WS_PORT)
After=network.target

[Service]
Type=simple
User=mosquitto
Group=mosquitto
ExecStart=/usr/sbin/mosquitto -c $MQ_DIR/mosquitto.conf
Restart=always
RestartSec=3
NoNewPrivileges=true

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl enable -q jdy2-mosquitto
systemctl restart jdy2-mosquitto
sleep 1
systemctl is-active -q jdy2-mosquitto || { journalctl -u jdy2-mosquitto -n 20 --no-pager; die "jdy2-mosquitto 没起来"; }
log "jdy2-mosquitto：$(systemctl is-active jdy2-mosquitto)  端口 $(ss -ltn | grep -cE ":($MQ_PORT|$MQ_WS_PORT) ")/2"

# ---- 6. php-fpm 池 + nginx 站点 ------------------------------------------------------------
pool="/etc/php-fpm.d/jdy2-$CT_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$CT_NAME  （第二套实例 5174 的消息中心 / 定时任务服务，/opt/jdy2/crontab）
; 由 /opt/jdy2/bin/14-crontab.sh 生成，别手改。
[jdy2-$CT_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$CT_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 12
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
request_terminate_timeout = 300s
request_slowlog_timeout = 30s
slowlog = /var/log/php-fpm/jdy2-$CT_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
env[CRONTAB_PHP_BIN] = /usr/bin/php
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$CT_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[memory_limit] = 512M
php_admin_value[max_execution_time] = 300
php_admin_value[upload_max_filesize] = 100M
php_admin_value[post_max_size] = 110M
php_admin_value[date.timezone] = Asia/Shanghai
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$CT_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$CT_NAME.sock ]] || die "池 jdy2-$CT_NAME socket 没起来"

site="/etc/nginx/conf.d/jdy2-$CT_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$CT_NAME → php-fpm 池 jdy2-$CT_NAME（第二套实例的消息中心 / 定时任务服务，仅本机可达）
# 对外由 5174 / 域名站点 \`location ^~ /crontab/\` 去前缀反代到这里；MQTT WebSocket 由 \`location = /crontab-mqtt\` 反代到 127.0.0.1:$MQ_WS_PORT。
# 由 /opt/jdy2/bin/14-crontab.sh 生成，别手改。
upstream jdy2_${CT_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$CT_NAME.sock;
    keepalive 8;
}
server {
    listen 127.0.0.1:$CT_PORT;
    server_name _;
    root $CT_ROOT;
    index index.php;
    access_log /var/log/nginx/jdy2-$CT_NAME.access.log main;
    error_log  /var/log/nginx/jdy2-$CT_NAME.error.log warn;
    client_max_body_size 110m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${CT_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${CT_NAME}_fpm; }
    # 上游路由：/web/{Controller}.{action}；其它路径回落到 web/index.php
    location / {
        try_files \$uri \$uri/ /web/index.php?\$args;
    }
    # 上游 Api.uploadfile 不限扩展名、用原文件名落盘：这里用前缀 location 截住 /upload/，regex 的 \.php\$ 永远匹配不到它；
    # 图片按原类型出（nosniff），其它一律 octet-stream + attachment，不让 .html/.svg 在 5174 同源下渲染（存储型 XSS → 偷 token）。
    location ^~ /upload/ {
        try_files \$uri =404;
        types { }
        default_type application/octet-stream;
        add_header X-Content-Type-Options nosniff always;
        add_header Content-Disposition attachment always;
        location ~* \.(gif|jpe?g|png|bmp|webp)\$ {
            types { image/gif gif; image/jpeg jpg jpeg; image/png png; image/bmp bmp; image/webp webp; }
            add_header X-Content-Type-Options nosniff always;
            add_header Cache-Control "public, max-age=2592000" always;
        }
    }
    location ~ ^/(configs|apps|vendor|runtime|mqtt|crontab|doc|nginx|command)(/|\$) { deny all; return 404; }
    location ~ ^/(composer\.(json|lock)|installcrontab\.sh|command\.bat|.*\.md)\$ { deny all; return 404; }
    location ~ /\. { deny all; }
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass jdy2_${CT_NAME}_fpm;
        fastcgi_keep_conn on;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    300s;
        fastcgi_read_timeout    300s;
        fastcgi_buffering off;
        fastcgi_request_buffering on;      # chunked POST 体要先缓冲，否则 php://input 为空（同 04-fpm-nginx.sh）
        fastcgi_hide_header X-Powered-By;
    }
}
EOF
nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
systemctl reload nginx; sleep 1

# ---- 7. cron：生成的任务清单装进 $CT_USER 用户 ------------------------------------------------
sync_sh="$JDY2_BIN/crontab-sync.sh"; guard_path "$sync_sh"
cat > "$sync_sh" <<EOF
#!/usr/bin/env bash
# jdy2：把 crontab 服务生成的任务清单 $CT_CRON_FILE 装进专用用户 $CT_USER 的 crontab（不碰 root）。
# 每分钟由 /etc/cron.d/jdy2-crontab-sync 跑；文件 md5 变了、或 runtime/cron.install-request 存在才重装。
#
# 安全卡口：上游 Api.addfactorymessage 把请求里的 minute/hour/day/month/week 原样拼进 cron 行（可用换行注入任意命令），
# t_title 也原样进注释行。这里对每一行做白名单：要么空行 / 注释，要么「5 个 cron 字段 + /usr/bin/php /opt/jdy2/crontab/<脚本> <纯字母数字参数>
# [2>&1 | /usr/bin/php /opt/jdy2/crontab/addcrontabrecord.php <参数>]」。任何一行不符 → 整个文件拒装，保留上一版，记日志。
set -euo pipefail
exec 9>"/opt/jdy2/run/crontab-sync.lock"; flock -n 9 || exit 0
f="$CT_CRON_FILE"; st="$CT_ROOT/runtime/cron.installed.md5"; req="$CT_ROOT/runtime/cron.install-request"; logf="$JDY2_LOG/crontab-sync.log"
[[ -f "\$f" ]] || exit 0
new=\$(md5sum "\$f" | cut -d' ' -f1); old=\$(cat "\$st" 2>/dev/null || true)
[[ "\$new" != "\$old" || -f "\$req" ]] || exit 0

field='[0-9*/,-]{1,20}'
arg='[A-Za-z0-9_./:-]{1,120}'
job="/usr/bin/php $CT_ROOT/[A-Za-z0-9_./-]{1,120}\\.php( \$arg){0,6}"
rec="( 2>&1 \\| /usr/bin/php $CT_ROOT/addcrontabrecord\\.php( \$arg){0,6})?"
line_re="^(\$field )\$field \$field \$field \$field \$job\$rec\$"
bad=0; n=0
while IFS= read -r line || [[ -n "\$line" ]]; do
  n=\$((n+1))
  [[ -z "\${line//[[:space:]]/}" ]] && continue
  [[ "\$line" =~ ^[[:space:]]*# ]] && { (( \${#line} <= 300 )) || bad=1; continue; }
  if [[ "\$line" == *..* ]] || ! [[ "\$line" =~ \$line_re ]]; then echo "\$(date '+%F %T') REFUSED line \$n: \${line:0:160}" >> "\$logf"; bad=1; fi
done < "\$f"
# 还要确认文件里没有裸的回车 / 控制字符（cron 字段注入的常见载体）
LC_ALL=C grep -qP '[\\x00-\\x08\\x0b-\\x1f\\x7f]' "\$f" && { echo "\$(date '+%F %T') REFUSED: control chars in cron file" >> "\$logf"; bad=1; }
if (( bad )); then
  echo "\$(date '+%F %T') cron file \$new NOT installed (whitelist failed); keeping previous" >> "\$logf"
  rm -f "\$req"; echo "\$new" > "\$st"      # 记下已审过这一版，别每分钟刷日志；文件再变会重新审
  exit 1
fi
crontab -u $CT_USER "\$f"
echo "\$new" > "\$st"; rm -f "\$req"
echo "\$(date '+%F %T') installed \$new (\$(grep -cvE '^\s*(#|\$)' "\$f" || true) jobs)" >> "\$logf"
EOF
install -d -m 755 /opt/jdy2/run
chmod 755 "$sync_sh"
cron_d=/etc/cron.d/jdy2-crontab-sync; guard_path "$cron_d"
cat > "$cron_d" <<EOF
# jdy2：每分钟把 crontab 服务生成的任务清单同步进 $CT_USER 用户的 crontab（见 14-crontab.sh）
CRON_TZ=Asia/Shanghai
* * * * * root $sync_sh >> $JDY2_LOG/crontab-sync.log 2>&1
EOF
chmod 644 "$cron_d"
# 空清单先装一次，确认 crontab -u 可用
[[ -f "$CT_CRON_FILE" ]] || printf '######CRONTAB定时任务=>请进入CRONTAB系统操作######\n' > "$CT_CRON_FILE"
chown "$RUN_USER:$RUN_GROUP" "$CT_CRON_FILE"; chmod 664 "$CT_CRON_FILE"
bash "$sync_sh" && log "cron：$CT_USER 的 crontab 已同步（$(crontab -u $CT_USER -l 2>/dev/null | grep -cvE '^\s*(#|$)' || echo 0) 条任务）"

# ---- 8. 网关 / forms-service：调 crontab 的地址改指本机 ---------------------------------------
gw_env="$JDY2_BE/backend/.env"
if [[ -f "$gw_env" ]]; then
  set_env "$gw_env" ATOMIC_CRONTAB_URL "http://127.0.0.1:$CT_PORT"
  artisan "$JDY2_BE/backend" config:clear >/dev/null 2>&1 || true
  log "网关 .env：ATOMIC_CRONTAB_URL=http://127.0.0.1:$CT_PORT（套餐到期提醒重建）"
fi
fs_env="$JDY2_BE/services/forms-service/.env"
if [[ -f "$fs_env" ]]; then
  set_env "$fs_env" CRONTAB_API_BASE_URL "http://127.0.0.1:$CT_PORT/web"
  artisan "$JDY2_BE/services/forms-service" config:clear >/dev/null 2>&1 || true
  log "forms-service .env：CRONTAB_API_BASE_URL=http://127.0.0.1:$CT_PORT/web（表单日期提醒推送）"
fi
if ! grep -q 'location \^~ /crontab/' /etc/nginx/conf.d/jdy2-front.conf 2>/dev/null; then
  log "5174 站点还没有 /crontab/ 入口，重跑 04-fpm-nginx.sh（幂等，只 reload）"
  bash "$JDY2_BIN/04-fpm-nginx.sh" | tail -3
fi

# ---- 8.5 密钥文件权限收紧（harden.sh，幂等）----------------------------------------------------
bash "$JDY2_BIN/harden.sh" | tail -4

# ---- 9. 健康 ---------------------------------------------------------------------------------
log "健康：公开清单 /web/Api.getcrontablist=$(http_code "http://127.0.0.1:$CT_PORT/web/Api.getcrontablist")  无 token 应 401：$(http_code "http://127.0.0.1:$CT_PORT/web/Api.mymessagebadge")  fpm-ping=$(curl -s -m 5 "http://127.0.0.1:$CT_PORT/fpm-ping" || echo none)"
log "经 5174 前缀：/crontab/web/Api.getcrontablist=$(http_code "http://127.0.0.1:$FRONT_PORT/crontab/web/Api.getcrontablist")  /crontab-mqtt(无 Upgrade 应 426)=$(http_code "http://127.0.0.1:$FRONT_PORT/crontab-mqtt")"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)  root crontab 行数=$(crontab -l 2>/dev/null | wc -l)（应与部署前相同）"
echo JDY2_14_DONE
