#!/usr/bin/env bash
# 12：身份桥微服务 bridge-service（普惠智巡 ↔ 津点云 5174：登录互通 + 组织单向推送；独立部署，不在上游 git 树里）
#     —— /opt/jdy2/bridge-service、库 jdy2_bridge、池 jdy2-bridge、127.0.0.1:9216；公网经 5174 前端站点 `location ^~ /bridge-api/` 去前缀反代。
#     幂等，可反复跑。
#     前置：本地 .\push-dir.ps1 -Local bridge-service -Remote /opt/jdy2/bridge-service -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git,.phpunit.result.cache
#     密钥：/opt/jdy2/jdy2.conf 里的 JDY2_BRIDGE_INBOUND_SECRET（= 普惠智巡 Atlas 登记的 outbound B）、JDY2_BRIDGE_OUTBOUND_SECRET（= 它的 inbound A）
#           由人工生成填写（openssl rand -hex 32），本脚本只搬运到 .env，不生成、不打印；没填就先以“未配置”状态起服务（health 可看、landing/events 503）。
#           JDY2_BRIDGE_INTERNAL_TOKEN（bridge-service ↔ users-service 内部口令）没有则自动生成。
#     users-service 侧：overlay 的 BridgeTokenServiceProvider 提供 POST /api/v1/internal/bridge/issue-token（apply-overlay.sh 叠加 + 写 .env）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

BR_ROOT=$JDY2_ROOT/bridge-service
BR_PORT=${JDY2_BRIDGE_PORT:-9216}
BR_DB=${DB_PREFIX}bridge
BR_NAME=bridge
guard_path "$BR_ROOT"; guard_db "$BR_DB"
[[ -f "$BR_ROOT/artisan" ]] || die "缺 $BR_ROOT（先 push-dir）"

# ---- 0. jdy2.conf：端口 + 内部口令（两把对接密钥只读不生成） ------------------------------
grep -qE '^JDY2_BRIDGE_PORT=' "$JDY2_CONF" || printf 'JDY2_BRIDGE_PORT=%s\n' "$BR_PORT" >> "$JDY2_CONF"
if ! grep -qE '^JDY2_BRIDGE_INTERNAL_TOKEN=.+' "$JDY2_CONF"; then
  printf 'JDY2_BRIDGE_INTERNAL_TOKEN=%s\n' "$(openssl rand -hex 24)" >> "$JDY2_CONF"; log "已生成 bridge ↔ users-service 内部口令（写入 jdy2.conf）"
fi
grep -qE '^JDY2_BRIDGE_INBOUND_SECRET=' "$JDY2_CONF" || printf 'JDY2_BRIDGE_INBOUND_SECRET=\n' >> "$JDY2_CONF"
grep -qE '^JDY2_BRIDGE_OUTBOUND_SECRET=' "$JDY2_CONF" || printf 'JDY2_BRIDGE_OUTBOUND_SECRET=\n' >> "$JDY2_CONF"
grep -qE '^JDY2_BRIDGE_PEER_BASE=' "$JDY2_CONF" || printf 'JDY2_BRIDGE_PEER_BASE=https://snap1.diandianjfb.cn/api\n' >> "$JDY2_CONF"
grep -qE '^JDY2_BRIDGE_PEER_LANDING=' "$JDY2_CONF" || printf 'JDY2_BRIDGE_PEER_LANDING=https://snap1.diandianjfb.cn/partner/sso/landing\n' >> "$JDY2_CONF"
chmod 600 "$JDY2_CONF"
load_conf
in_len=${#JDY2_BRIDGE_INBOUND_SECRET}; out_len=${#JDY2_BRIDGE_OUTBOUND_SECRET}
(( in_len > 0 )) || warn "jdy2.conf 里 JDY2_BRIDGE_INBOUND_SECRET 为空：普惠智巡签的 assertion / webhook 暂时验不了（填好后重跑本脚本）"
(( out_len > 0 )) || warn "jdy2.conf 里 JDY2_BRIDGE_OUTBOUND_SECRET 为空：津点云 → 普惠智巡 出站登录暂时不可用（填好后重跑本脚本）"
[[ -n "$JDY2_BRIDGE_INBOUND_SECRET" && "$JDY2_BRIDGE_INBOUND_SECRET" == "$JDY2_BRIDGE_OUTBOUND_SECRET" ]] && warn "两把密钥相同！方案要求 A ≠ B"

# ---- 1. 数据库 --------------------------------------------------------------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$BR_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql_root -e "GRANT ALL ON \`$BR_DB\`.* TO '$DB_USER'@'localhost'; GRANT ALL ON \`$BR_DB\`.* TO '$DB_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" || true
log "库 $BR_DB 就绪"

# ---- 2. .env ----------------------------------------------------------------------
f="$BR_ROOT/.env"
[[ -f "$f" ]] || cp "$BR_ROOT/.env.example" "$f"
set_env "$f" APP_NAME jdy2-bridge
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$BR_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST 127.0.0.1
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$BR_DB"
set_env "$f" DB_USERNAME "$DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_DB_PASS"
set_env "$f" CACHE_STORE file
set_env "$f" SESSION_DRIVER array
set_env "$f" QUEUE_CONNECTION sync
set_env "$f" FILESYSTEM_DISK local
set_env "$f" BRIDGE_SELF_CODE "${JDY2_BRIDGE_SELF_CODE:-jdy2}"
set_env "$f" BRIDGE_PEER_CODE "${JDY2_BRIDGE_PEER_CODE:-yinhuan-bridge}"
set_env "$f" BRIDGE_PEER_BASE "$JDY2_BRIDGE_PEER_BASE"
set_env "$f" BRIDGE_PEER_LANDING "$JDY2_BRIDGE_PEER_LANDING"
set_env "$f" BRIDGE_INBOUND_SECRET "$JDY2_BRIDGE_INBOUND_SECRET"
set_env "$f" BRIDGE_OUTBOUND_SECRET "$JDY2_BRIDGE_OUTBOUND_SECRET"
set_env "$f" BRIDGE_INTERNAL_TOKEN "$JDY2_BRIDGE_INTERNAL_TOKEN"
set_env "$f" BRIDGE_AUTO_PROVISION "${JDY2_BRIDGE_AUTO_PROVISION:-true}"
set_env "$f" BRIDGE_ALLOW_SUPER_ADMIN "${JDY2_BRIDGE_ALLOW_SUPER_ADMIN:-false}"
set_env "$f" BRIDGE_PUBLIC_PREFIX /bridge-api
set_env "$f" BRIDGE_PUBLIC_BASE "${JDY2_BRIDGE_PUBLIC_BASE:-$PUBLIC_BASE}"
set_env "$f" VUEWEB_HOME /
# 平台内网地址：users / company 池端口取 lib.sh APPS，网关 8081
users_port=$(for line in "${APPS[@]}"; do set -- $line; [[ "$1" == users ]] && echo "$2"; done; true)
company_port=$(for line in "${APPS[@]}"; do set -- $line; [[ "$1" == company ]] && echo "$2"; done; true)
set_env "$f" USERS_SERVICE_URL "http://127.0.0.1:${users_port:-9206}"
set_env "$f" COMPANY_SERVICE_URL "http://127.0.0.1:${company_port:-9207}"
set_env "$f" GATEWAY_URL "http://127.0.0.1:$GW_PORT"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"
log ".env 已写（inbound 密钥长度 $in_len、outbound 密钥长度 $out_len、内部口令长度 ${#JDY2_BRIDGE_INTERNAL_TOKEN}）"

# ---- 3. composer / key / migrate --------------------------------------------------
mkdir -p "$BR_ROOT/storage/logs" "$BR_ROOT/storage/app/private" "$BR_ROOT/storage/framework/"{cache,sessions,views} "$BR_ROOT/bootstrap/cache"
log "composer install"
if ! (cd "$BR_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$BR_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$BR_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
chown -R $RUN_USER:$RUN_GROUP "$BR_ROOT/storage" "$BR_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$BR_ROOT/storage" "$BR_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$BR_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$BR_ROOT" optimize:clear >/dev/null
artisan "$BR_ROOT" migrate --force > "$JDY2_LOG/migrate-bridge.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-bridge.log"; die "bridge migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-bridge.log" || true) 个已执行"
chown -R $RUN_USER:$RUN_GROUP "$BR_ROOT/storage" "$BR_ROOT/bootstrap/cache"

# ---- 4. php-fpm 池 + nginx 站点 ---------------------------------------------------
pool="/etc/php-fpm.d/jdy2-$BR_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$BR_NAME  （第二套实例 5174 的身份桥微服务 /opt/jdy2/bridge-service）
; 由 /opt/jdy2/bin/12-bridge-service.sh 生成，别手改。
[jdy2-$BR_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$BR_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 8
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
request_terminate_timeout = 120s
request_slowlog_timeout = 30s
slowlog = /var/log/php-fpm/jdy2-$BR_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$BR_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[max_execution_time] = 120
php_admin_value[upload_max_filesize] = 2M
php_admin_value[post_max_size] = 4M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$BR_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$BR_NAME.sock ]] || die "池 jdy2-$BR_NAME socket 没起来"

site="/etc/nginx/conf.d/jdy2-$BR_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$BR_NAME → php-fpm 池 jdy2-$BR_NAME（第二套实例的身份桥微服务，仅本机可达）
# 公网入口是 5174 前端站点的 location ^~ /bridge-api/（去前缀反代到这里）。
# 由 /opt/jdy2/bin/12-bridge-service.sh 生成，别手改。
upstream jdy2_${BR_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$BR_NAME.sock;
    keepalive 8;
}
server {
    listen 127.0.0.1:$BR_PORT;
    server_name _;
    root $BR_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$BR_NAME.access.log main;
    error_log  /var/log/nginx/jdy2-$BR_NAME.error.log warn;
    client_max_body_size 4m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${BR_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${BR_NAME}_fpm; }
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${BR_NAME}_fpm;
        fastcgi_keep_conn on;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    120s;
        fastcgi_read_timeout    120s;
        fastcgi_buffering off;
        fastcgi_request_buffering off;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
systemctl reload nginx; sleep 1

# ---- 5. users-service：内部口令 + overlay 的 issue-token 路由 -------------------------
users_root="$JDY2_BE/services/users-service"
if [[ -f "$users_root/.env" ]]; then
  set_env "$users_root/.env" BRIDGE_INTERNAL_TOKEN "$JDY2_BRIDGE_INTERNAL_TOKEN"
  artisan "$users_root" optimize:clear >/dev/null 2>&1 || true
  log "users-service .env：BRIDGE_INTERNAL_TOKEN 已写"
else
  warn "没找到 users-service .env（$users_root/.env），BRIDGE_INTERNAL_TOKEN 要手工加"
fi
if [[ -f "$JDY2_BIN/apply-overlay.sh" ]]; then
  log "叠 overlay（users-service BridgeTokenServiceProvider）"
  bash "$JDY2_BIN/apply-overlay.sh" backend | tail -3
fi
if ! grep -q 'location \^~ /bridge-api/' /etc/nginx/conf.d/jdy2-front.conf 2>/dev/null; then
  log "5174 前端站点还没有 /bridge-api/ 入口，重跑 04-fpm-nginx.sh（幂等，只 reload）"
  bash "$JDY2_BIN/04-fpm-nginx.sh" | tail -3
fi

# ---- 6. 定时清理（jti / ticket / 旧事件）----------------------------------------------
cron="/etc/cron.d/jdy2-bridge-purge"; guard_path "$cron"
cat > "$cron" <<EOF
# jdy2 身份桥：每小时清过期 jti / ticket / 旧事件（由 12-bridge-service.sh 生成）
17 * * * * $RUN_USER cd $BR_ROOT && php artisan bridge:purge >> $BR_ROOT/storage/logs/purge.log 2>&1
EOF
chmod 644 "$cron"

# ---- 7. 健康 ----------------------------------------------------------------------
log "健康：/up=$(http_code "http://127.0.0.1:$BR_PORT/up") /health=$(http_code "http://127.0.0.1:$BR_PORT/health")"
log "配置：$(curl -s -m 5 "http://127.0.0.1:$BR_PORT/health")"
log "公网入口：$FRONT_PORT/bridge-api/health=$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/health")   无签名 ping 应 401（密钥未填时 503）：$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/bridge/v1/ping")   无票落地页应 400：$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/sso/landing")"
log "users-service issue-token（无口令应 403）：$(curl -s -o /dev/null -m 10 -w '%{http_code}' -X POST "http://127.0.0.1:${users_port:-9206}/api/v1/internal/bridge/issue-token" -H 'Accept: application/json' || true)"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)"
echo JDY2_12_DONE
