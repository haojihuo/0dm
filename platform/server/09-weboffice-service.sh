#!/usr/bin/env bash
# 09：WebOffice 微服务（WPS WebOffice 开放平台接入；独立部署，不在上游 git 树里）
#     —— /opt/jdy2/weboffice-service、库 jdy2_weboffice、池 jdy2-weboffice、127.0.0.1:9214。幂等，可反复跑。
#     前置：本地 .\push-dir.ps1 -Local weboffice-service -Remote /opt/jdy2/weboffice-service -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git
#     WPS 应用凭据：写在 /opt/jdy2/jdy2.conf 里的 JDY2_WPS_APP_ID / JDY2_WPS_APP_SECRET（控制台 solution.wps.cn → 应用管理），
#     本脚本只搬到 .env，不打印。没填就先把服务跑起来（/config 会报 enabled=false），填好后重跑本脚本即可。
#     网关侧：给 newcube/backend/.env 加 ATOMIC_WEBOFFICE_URL，并把 /wps/ 直通加进 5174 前端站点（重跑 04 的 render_front）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

WO_ROOT=$JDY2_ROOT/weboffice-service
WO_PORT=${JDY2_WEBOFFICE_PORT:-9214}
WO_DB=${DB_PREFIX}weboffice
WO_NAME=weboffice
guard_path "$WO_ROOT"; guard_db "$WO_DB"
[[ -f "$WO_ROOT/artisan" ]] || die "缺 $WO_ROOT（先 push-dir）"

# ---- 0. jdy2.conf：端口 / 凭据占位 --------------------------------------------------
grep -qE '^JDY2_WEBOFFICE_PORT=' "$JDY2_CONF" || printf 'JDY2_WEBOFFICE_PORT=%s\n' "$WO_PORT" >> "$JDY2_CONF"
grep -qE '^JDY2_WPS_APP_ID=' "$JDY2_CONF" || printf 'JDY2_WPS_APP_ID=\n' >> "$JDY2_CONF"
grep -qE '^JDY2_WPS_APP_SECRET=' "$JDY2_CONF" || printf 'JDY2_WPS_APP_SECRET=\n' >> "$JDY2_CONF"
chmod 600 "$JDY2_CONF"
load_conf
[[ -n "${JDY2_WPS_APP_ID:-}" && -n "${JDY2_WPS_APP_SECRET:-}" ]] || warn "jdy2.conf 里 JDY2_WPS_APP_ID / JDY2_WPS_APP_SECRET 还是空的，服务会以「未配置」状态运行"

# ---- 1. 数据库 --------------------------------------------------------------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$WO_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql_root -e "GRANT ALL ON \`$WO_DB\`.* TO '$DB_USER'@'localhost'; GRANT ALL ON \`$WO_DB\`.* TO '$DB_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" || true
log "库 $WO_DB 就绪"

# ---- 2. .env ----------------------------------------------------------------------
f="$WO_ROOT/.env"
[[ -f "$f" ]] || cp "$WO_ROOT/.env.example" "$f"
set_env "$f" APP_NAME jdy2-weboffice
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$WO_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST 127.0.0.1
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$WO_DB"
set_env "$f" DB_USERNAME "$DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_DB_PASS"
set_env "$f" CACHE_STORE file
set_env "$f" SESSION_DRIVER file
set_env "$f" QUEUE_CONNECTION sync
set_env "$f" FILESYSTEM_DISK local
set_env "$f" WPS_APP_ID "${JDY2_WPS_APP_ID:-}"
set_env "$f" WPS_APP_SECRET "${JDY2_WPS_APP_SECRET:-}"
set_env "$f" WPS_ENDPOINT "${JDY2_WPS_ENDPOINT:-https://o.wpsgo.com}"
set_env "$f" WPS_SIGNATURE_ENABLED true
set_env "$f" WPS_SIGNATURE_SKEW_SECONDS 900
set_env "$f" WEBOFFICE_PUBLIC_BASE "${JDY2_WEBOFFICE_PUBLIC_BASE:-$PUBLIC_BASE/wps}"
set_env "$f" WEBOFFICE_TOKEN_TTL 7200
set_env "$f" WEBOFFICE_LINK_TTL 1800
set_env "$f" WEBOFFICE_MAX_FILE_MB 50
set_env "$f" WEBOFFICE_FETCH_ALLOW_HOSTS "$PUBLIC_HOST${PUBLIC_DOMAIN:+,$PUBLIC_DOMAIN}"
set_env "$f" GATEWAY_URL "http://127.0.0.1:$GW_PORT"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"

# ---- 3. composer / key / migrate --------------------------------------------------
# push-dir 不带 storage / bootstrap/cache，先把目录建出来（package:discover 要写 bootstrap/cache）
mkdir -p "$WO_ROOT/storage/logs" "$WO_ROOT/storage/app/private" "$WO_ROOT/storage/framework/"{cache,sessions,views} "$WO_ROOT/bootstrap/cache"
log "composer install"
if ! (cd "$WO_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$WO_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$WO_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
chown -R $RUN_USER:$RUN_GROUP "$WO_ROOT/storage" "$WO_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$WO_ROOT/storage" "$WO_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$WO_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$WO_ROOT" optimize:clear >/dev/null
artisan "$WO_ROOT" migrate --force > "$JDY2_LOG/migrate-weboffice.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-weboffice.log"; die "weboffice migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-weboffice.log" || true) 个已执行"
chown -R $RUN_USER:$RUN_GROUP "$WO_ROOT/storage" "$WO_ROOT/bootstrap/cache"

# ---- 4. php-fpm 池 + nginx 站点 ---------------------------------------------------
pool="/etc/php-fpm.d/jdy2-$WO_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$WO_NAME  （第二套实例 5174 的 WebOffice 微服务，/opt/jdy2/weboffice-service）
; 由 /opt/jdy2/bin/09-weboffice-service.sh 生成，别手改。
[jdy2-$WO_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$WO_NAME.sock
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
slowlog = /var/log/php-fpm/jdy2-$WO_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$WO_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 512M
php_admin_value[max_execution_time] = 300
php_admin_value[upload_max_filesize] = 60M
php_admin_value[post_max_size] = 60M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$WO_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$WO_NAME.sock ]] || die "池 jdy2-$WO_NAME socket 没起来"

site="/etc/nginx/conf.d/jdy2-$WO_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$WO_NAME → php-fpm 池 jdy2-$WO_NAME（第二套实例的 WebOffice 微服务，仅本机可达）
# 业务接口由网关 8081 透传 /api/v1/weboffice/*；WPS 回调由 5174 前端站点 /wps/ 直通到这里。
# 由 /opt/jdy2/bin/09-weboffice-service.sh 生成，别手改。
upstream jdy2_${WO_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$WO_NAME.sock;
    keepalive 8;
}
server {
    listen 127.0.0.1:$WO_PORT;
    server_name _;
    root $WO_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$WO_NAME.access.log main;
    error_log  /var/log/nginx/jdy2-$WO_NAME.error.log warn;
    client_max_body_size 60m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${WO_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${WO_NAME}_fpm; }
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${WO_NAME}_fpm;
        fastcgi_keep_conn on;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    300s;
        fastcgi_read_timeout    300s;
        fastcgi_buffering off;
        fastcgi_request_buffering off;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
systemctl reload nginx; sleep 1

# ---- 5. 网关：ATOMIC_WEBOFFICE_URL + 5174 前端站点 /wps/ 直通 ----------------------
gw_env="$JDY2_BE/backend/.env"
if [[ -f "$gw_env" ]]; then
  set_env "$gw_env" ATOMIC_WEBOFFICE_URL "http://127.0.0.1:$WO_PORT"
  artisan "$JDY2_BE/backend" config:clear >/dev/null 2>&1 || true
  log "网关 .env：ATOMIC_WEBOFFICE_URL=http://127.0.0.1:$WO_PORT"
else
  warn "没找到网关 .env（$gw_env），ATOMIC_WEBOFFICE_URL 要手工加"
fi
if ! grep -q 'location \^~ /wps/' /etc/nginx/conf.d/jdy2-front.conf 2>/dev/null; then
  log "5174 前端站点还没有 /wps/ 直通，重跑 04-fpm-nginx.sh（幂等，只 reload）"
  bash "$JDY2_BIN/04-fpm-nginx.sh" | tail -3
fi

# ---- 6. 健康 ----------------------------------------------------------------------
log "健康：/up=$(http_code "http://127.0.0.1:$WO_PORT/up") /health=$(http_code "http://127.0.0.1:$WO_PORT/health")  via 5174 /wps/health=$(http_code "http://127.0.0.1:$FRONT_PORT/wps/health")"
log "配置：$(curl -s -m 5 "http://127.0.0.1:$WO_PORT/health")"
log "网关透传（应为 401，说明路由在、鉴权在）：$(http_code "http://127.0.0.1:$GW_PORT/api/v1/weboffice/config")"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)"
echo JDY2_09_DONE
