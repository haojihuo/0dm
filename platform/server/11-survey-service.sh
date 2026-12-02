#!/usr/bin/env bash
# 11：问卷微服务（问卷星式可视化问卷；独立部署，不在上游 git 树里）
#     —— /opt/jdy2/survey-service、库 jdy2_survey、池 jdy2-survey、127.0.0.1:9215；H5 填写页构建到 survey-service/h5/dist，
#        由 5174 前端站点 `location ^~ /s/` 直接静态服务（短链 http://114.66.45.215:5174/s/<code>）。幂等，可反复跑。
#     前置：本地 .\push-dir.ps1 -Local survey-service -Remote /opt/jdy2/survey-service -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git,h5/node_modules,h5/dist
#     网关侧：newcube/backend/.env 加 ATOMIC_SURVEY_URL / SURVEY_MENU_INJECT（apply-overlay.sh 也会写），
#            /api/v1/survey/*（鉴权）与 /api/v1/survey-public/*（公开）由 overlay 的 SurveyBridgeServiceProvider 透传。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

SV_ROOT=$JDY2_ROOT/survey-service
SV_PORT=${JDY2_SURVEY_PORT:-9215}
SV_DB=${DB_PREFIX}survey
SV_NAME=survey
guard_path "$SV_ROOT"; guard_db "$SV_DB"
[[ -f "$SV_ROOT/artisan" ]] || die "缺 $SV_ROOT（先 push-dir）"
[[ -f "$SV_ROOT/h5/package.json" ]] || die "缺 $SV_ROOT/h5（push-dir 没带上 h5 目录？）"

# ---- 0. jdy2.conf：端口 --------------------------------------------------------------
grep -qE '^JDY2_SURVEY_PORT=' "$JDY2_CONF" || printf 'JDY2_SURVEY_PORT=%s\n' "$SV_PORT" >> "$JDY2_CONF"
chmod 600 "$JDY2_CONF"
load_conf

# ---- 1. 数据库 --------------------------------------------------------------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$SV_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql_root -e "GRANT ALL ON \`$SV_DB\`.* TO '$DB_USER'@'localhost'; GRANT ALL ON \`$SV_DB\`.* TO '$DB_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" || true
log "库 $SV_DB 就绪"

# ---- 2. .env ----------------------------------------------------------------------
f="$SV_ROOT/.env"
[[ -f "$f" ]] || cp "$SV_ROOT/.env.example" "$f"
set_env "$f" APP_NAME jdy2-survey
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$SV_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST 127.0.0.1
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$SV_DB"
set_env "$f" DB_USERNAME "$DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_DB_PASS"
set_env "$f" CACHE_STORE file
set_env "$f" SESSION_DRIVER file
set_env "$f" QUEUE_CONNECTION sync
set_env "$f" FILESYSTEM_DISK local
set_env "$f" SURVEY_PUBLIC_BASE "${JDY2_SURVEY_PUBLIC_BASE:-$PUBLIC_BASE/s}"
set_env "$f" SURVEY_MAX_FILE_MB 10
set_env "$f" SURVEY_MAX_FILES_PER_QUESTION 5
set_env "$f" SURVEY_PUBLIC_RATE_PER_MINUTE 60
# 权限等级来自 company-service（jdy2 实例的 company 池端口，见 lib.sh APPS）
company_port=$(for line in "${APPS[@]}"; do set -- $line; [[ "$1" == company ]] && echo "$2"; done; true)
set_env "$f" COMPANY_SERVICE_URL "http://127.0.0.1:${company_port:-9207}"
set_env "$f" PLATFORM_CACHE_TTL 60
chmod 640 "$f"; chown root:$RUN_GROUP "$f"

# ---- 3. composer / key / migrate / seed -------------------------------------------
mkdir -p "$SV_ROOT/storage/logs" "$SV_ROOT/storage/app/private" "$SV_ROOT/storage/framework/"{cache,sessions,views} "$SV_ROOT/bootstrap/cache"
log "composer install"
if ! (cd "$SV_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$SV_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$SV_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
php -m | grep -qi '^gd$' || warn "PHP 没有 gd 扩展：二维码接口会 500（dnf install php-gd 后 reload php-fpm）"
php -m | grep -qi '^zip$' || warn "PHP 没有 zip 扩展：Excel 导出会 500（dnf install php-zip 后 reload php-fpm）"
chown -R $RUN_USER:$RUN_GROUP "$SV_ROOT/storage" "$SV_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$SV_ROOT/storage" "$SV_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$SV_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$SV_ROOT" optimize:clear >/dev/null
artisan "$SV_ROOT" migrate --force > "$JDY2_LOG/migrate-survey.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-survey.log"; die "survey migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-survey.log" || true) 个已执行"
artisan "$SV_ROOT" db:seed --class=TemplateSeeder --force >/dev/null 2>&1 && log "内置模板已就绪（updateOrCreate，幂等）" || warn "TemplateSeeder 执行失败（不影响服务）"
chown -R $RUN_USER:$RUN_GROUP "$SV_ROOT/storage" "$SV_ROOT/bootstrap/cache"

# ---- 4. H5 构建（/s/ 静态页） -------------------------------------------------------
log "H5 构建（pnpm install + vite build → h5/dist）"
(
  cd "$SV_ROOT/h5" || exit 1
  pnpm install --prefer-offline 2>&1 | tail -2
  pnpm exec vite build 2>&1 | grep -vE '^\s*$|transforming|rendering chunks|computing gzip' | tail -4
) || die "H5 构建失败"
[[ -f "$SV_ROOT/h5/dist/index.html" ]] || die "H5 构建没有产出 dist/index.html"
chmod -R a+rX "$SV_ROOT/h5/dist"; chmod a+rx "$SV_ROOT" "$SV_ROOT/h5"

# ---- 5. php-fpm 池 + nginx 站点 ---------------------------------------------------
pool="/etc/php-fpm.d/jdy2-$SV_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$SV_NAME  （第二套实例 5174 的问卷微服务，/opt/jdy2/survey-service）
; 由 /opt/jdy2/bin/11-survey-service.sh 生成，别手改。
[jdy2-$SV_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$SV_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 16
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 6
pm.max_requests = 500
request_terminate_timeout = 300s
request_slowlog_timeout = 30s
slowlog = /var/log/php-fpm/jdy2-$SV_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$SV_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 512M
php_admin_value[max_execution_time] = 300
php_admin_value[upload_max_filesize] = 12M
php_admin_value[post_max_size] = 16M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$SV_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$SV_NAME.sock ]] || die "池 jdy2-$SV_NAME socket 没起来"

site="/etc/nginx/conf.d/jdy2-$SV_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$SV_NAME → php-fpm 池 jdy2-$SV_NAME（第二套实例的问卷微服务，仅本机可达）
# 业务接口由网关 8081 透传 /api/v1/survey/*（鉴权）与 /api/v1/survey-public/*（公开）；H5 静态页由 5174 前端站点 /s/ 直接服务。
# 由 /opt/jdy2/bin/11-survey-service.sh 生成，别手改。
upstream jdy2_${SV_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$SV_NAME.sock;
    keepalive 8;
}
server {
    listen 127.0.0.1:$SV_PORT;
    server_name _;
    root $SV_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$SV_NAME.access.log main;
    error_log  /var/log/nginx/jdy2-$SV_NAME.error.log warn;
    client_max_body_size 16m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${SV_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${SV_NAME}_fpm; }
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${SV_NAME}_fpm;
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

# ---- 6. 网关：ATOMIC_SURVEY_URL + 5174 前端站点 /s/ 静态 ----------------------------
gw_env="$JDY2_BE/backend/.env"
if [[ -f "$gw_env" ]]; then
  set_env "$gw_env" ATOMIC_SURVEY_URL "http://127.0.0.1:$SV_PORT"
  set_env "$gw_env" SURVEY_MENU_INJECT "${JDY2_SURVEY_MENU_INJECT:-true}"
  artisan "$JDY2_BE/backend" config:clear >/dev/null 2>&1 || true
  log "网关 .env：ATOMIC_SURVEY_URL=http://127.0.0.1:$SV_PORT  SURVEY_MENU_INJECT=${JDY2_SURVEY_MENU_INJECT:-true}"
else
  warn "没找到网关 .env（$gw_env），ATOMIC_SURVEY_URL 要手工加"
fi
if ! grep -q 'location \^~ /s/' /etc/nginx/conf.d/jdy2-front.conf 2>/dev/null; then
  log "5174 前端站点还没有 /s/ 静态入口，重跑 04-fpm-nginx.sh（幂等，只 reload）"
  bash "$JDY2_BIN/04-fpm-nginx.sh" | tail -3
fi

# ---- 7. 健康 ----------------------------------------------------------------------
log "健康：/up=$(http_code "http://127.0.0.1:$SV_PORT/up") /health=$(http_code "http://127.0.0.1:$SV_PORT/health")"
log "配置：$(curl -s -m 5 "http://127.0.0.1:$SV_PORT/health")"
log "网关透传（鉴权入口应为 401）：$(http_code "http://127.0.0.1:$GW_PORT/api/v1/survey/me")   公开入口不存在的码应为 404：$(http_code "http://127.0.0.1:$GW_PORT/api/v1/survey-public/zzzz")"
log "H5：/s/=$(http_code "http://127.0.0.1:$FRONT_PORT/s/")  /s/preview=$(http_code "http://127.0.0.1:$FRONT_PORT/s/preview")  /s/abcdef(回落 index)=$(http_code "http://127.0.0.1:$FRONT_PORT/s/abcdef")"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)"
echo JDY2_11_DONE
