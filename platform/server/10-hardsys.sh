#!/usr/bin/env bash
# 10：写死系统控制面 hardsys/console（Laravel；独立部署，不在上游 git 树里）
#     —— /opt/jdy2/hardsys/console、库 jdy2_hardsys、池 jdy2-hardsys（运行用户 jdy2-hs，组 nginx）、127.0.0.1:9301。幂等，可反复跑。
#     前置：本地 .\push-dir.ps1 -Local hardsys -Remote /opt/jdy2/hardsys -Exclude vendor,node_modules,.env,storage,bootstrap/cache,.git,.phpunit.cache,.phpunit.result.cache
#     模型/搜索密钥：/opt/jdy2/hardsys/.env.secrets（640 root:nginx，手工放好）；本脚本只把非空键并进 console/.env，不打印任何值。
#     为什么池用户是 jdy2-hs：沙箱是 rootless podman，容器必须由 jdy2-hs（uid 1000，已 enable-linger + cgroup 委派）拉起，
#     PHP 进程本身就以 jdy2-hs 跑，省掉 sudo 提权面。jdy2-hs 加进 nginx 组以读取 root:nginx 640 的 .env。
#     可选：HS_SMOKE=1 bash 10-hardsys.sh → 末尾顺带跑 hs:sandbox-smoke（不调模型，不花钱）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

HS_ROOT=$JDY2_ROOT/hardsys
HS_CONSOLE=$HS_ROOT/console
HS_SECRETS=$HS_ROOT/.env.secrets
HS_PORT=${JDY2_HARDSYS_PORT:-9301}
HS_DB=${DB_PREFIX}hardsys
HS_NAME=hardsys
HS_USER=jdy2-hs
HS_UID=$(id -u "$HS_USER" 2>/dev/null || true)
guard_path "$HS_ROOT"; guard_db "$HS_DB"
[[ -f "$HS_CONSOLE/artisan" ]] || die "缺 $HS_CONSOLE（先 push-dir）"
[[ -n "$HS_UID" ]] || die "系统用户 $HS_USER 不存在（第 0 批应已建）"
[[ -f "$HS_SECRETS" ]] || warn "没有 $HS_SECRETS，模型/搜索会以「未配置」状态运行"

hs_artisan() {   # 以 jdy2-hs 身份跑 artisan（storage 归它，沙箱也由它拉）
  guard_path "$HS_CONSOLE"
  # 必须先 cd：runuser 会继承 root 的 cwd（/root），jdy2-hs 进不去 → proc_open/posix_spawn Permission denied
  # DBUS_SESSION_BUS_ADDRESS 没有的话 podman 退回 cgroupfs，--memory/--cpus 静默失效
  (cd "$HS_CONSOLE" && runuser -u "$HS_USER" -- env HOME="/home/$HS_USER" XDG_RUNTIME_DIR="/run/user/$HS_UID" \
    DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$HS_UID/bus" php artisan "$@" --no-interaction </dev/null)
}
merge_env_key() {   # merge_env_key <file> <KEY> <VALUE>：值原样写入（不经 sed，密钥里的 / | & 都安全），不回显
  local f="$1"
  guard_path "$f"
  K="$2" V="$3" awk '
    BEGIN { done = 0 }
    $0 ~ "^#?[ \t]*" ENVIRON["K"] "=" { if (!done) { print ENVIRON["K"] "=" ENVIRON["V"]; done = 1 }; next }
    { print }
    END { if (!done) print ENVIRON["K"] "=" ENVIRON["V"] }' "$f" > "$f.tmp" && mv "$f.tmp" "$f"
}

# ---- 0. jdy2.conf：端口；运行用户组、linger ---------------------------------------
grep -qE '^JDY2_HARDSYS_PORT=' "$JDY2_CONF" || printf 'JDY2_HARDSYS_PORT=%s\n' "$HS_PORT" >> "$JDY2_CONF"
chmod 600 "$JDY2_CONF"
id -nG "$HS_USER" | tr ' ' '\n' | grep -qx "$RUN_GROUP" || { usermod -aG "$RUN_GROUP" "$HS_USER"; log "$HS_USER 已加入 $RUN_GROUP 组"; }
loginctl enable-linger "$HS_USER" 2>/dev/null || true
systemctl start "user@$HS_UID.service" 2>/dev/null || true
[[ -d "/run/user/$HS_UID" ]] || warn "/run/user/$HS_UID 不存在，rootless podman 会起不来"
chown root:$RUN_GROUP "$HS_ROOT"; chmod 750 "$HS_ROOT"
[[ -f "$HS_SECRETS" ]] && { chown root:$RUN_GROUP "$HS_SECRETS"; chmod 640 "$HS_SECRETS"; }
mkdir -p "$HS_ROOT/evals" "$HS_ROOT/base-kit" "$HS_ROOT/gateway" "$HS_ROOT/workspaces"
chown "$HS_USER:$RUN_GROUP" "$HS_ROOT/workspaces"; chmod 770 "$HS_ROOT/workspaces"

# ---- 1. 数据库 --------------------------------------------------------------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$HS_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql_root -e "GRANT ALL ON \`$HS_DB\`.* TO '$DB_USER'@'localhost'; GRANT ALL ON \`$HS_DB\`.* TO '$DB_USER'@'127.0.0.1'; FLUSH PRIVILEGES;" || true
log "库 $HS_DB 就绪"

# 建库建号用的管理账号 jdy2_hsadmin：只对 jdy2\_hs\_% 有权（WITH GRANT OPTION）+ 全局 CREATE USER；碰不到别的库。
# 密码生成一次存 jdy2.conf（600 root），不回显。
HS_DB_ADMIN=jdy2_hsadmin
if ! grep -qE '^JDY2_HS_DB_ADMIN_PASS=' "$JDY2_CONF"; then
  printf 'JDY2_HS_DB_ADMIN_PASS=%s\n' "$(openssl rand -hex 24)" >> "$JDY2_CONF"; log "已生成 $HS_DB_ADMIN 密码（写入 jdy2.conf）"
fi
if ! grep -qE '^JDY2_HS_BRIDGE_TOKEN=' "$JDY2_CONF"; then
  printf 'JDY2_HS_BRIDGE_TOKEN=%s\n' "$(openssl rand -hex 24)" >> "$JDY2_CONF"; log "已生成网关→控制面桥接口令（写入 jdy2.conf）"
fi
load_conf
mysql_root -e "CREATE USER IF NOT EXISTS '$HS_DB_ADMIN'@'127.0.0.1' IDENTIFIED BY '$JDY2_HS_DB_ADMIN_PASS';
ALTER USER '$HS_DB_ADMIN'@'127.0.0.1' IDENTIFIED BY '$JDY2_HS_DB_ADMIN_PASS';
GRANT ALL PRIVILEGES ON \`jdy2\_hs\_%\`.* TO '$HS_DB_ADMIN'@'127.0.0.1' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO '$HS_DB_ADMIN'@'127.0.0.1';
FLUSH PRIVILEGES;" || die "建 $HS_DB_ADMIN 失败"
log "MySQL 管理账号 $HS_DB_ADMIN@127.0.0.1 就绪（仅 jdy2_hs_%）"

# ---- 2. .env（基础项 + 并入 .env.secrets） -------------------------------------------
f="$HS_CONSOLE/.env"
[[ -f "$f" ]] || cp "$HS_CONSOLE/.env.example" "$f"
set_env "$f" APP_NAME jdy2-hardsys
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$HS_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_LEVEL info
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST 127.0.0.1
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$HS_DB"
set_env "$f" DB_USERNAME "$DB_USER"
merge_env_key "$f" DB_PASSWORD "$JDY2_DB_PASS"
set_env "$f" CACHE_STORE file
set_env "$f" SESSION_DRIVER file
set_env "$f" QUEUE_CONNECTION database
set_env "$f" DB_QUEUE_RETRY_AFTER 7300      # 必须 > worker --timeout（7200），否则长任务跑一半会被当成卡死重新投递
set_env "$f" FILESYSTEM_DISK local
set_env "$f" HARDSYS_PUBLIC_BASE "$PUBLIC_BASE"
set_env "$f" GATEWAY_URL "http://127.0.0.1:$GW_PORT"
set_env "$f" HARDSYS_EVALS_PATH "$HS_ROOT/evals"
set_env "$f" SANDBOX_DRIVER podman
set_env "$f" SANDBOX_RUN_USER "$HS_USER"
set_env "$f" SANDBOX_RUNTIME_DIR "/run/user/$HS_UID"
set_env "$f" SANDBOX_PUBLISH_HOST 127.0.0.1
set_env "$f" SANDBOX_USERNS "keep-id:uid=10001,gid=10001"
# 第 1 批：部署 / 网关 / 数据库中继
set_env "$f" HS_WORKSPACES_PATH "$HS_ROOT/workspaces"
set_env "$f" HS_RUNTIME_IMAGE "localhost/jdy2-hs-runtime:php8.3"
set_env "$f" HS_GATEWAY_SOCKET_DIR /run/jdy2-hs/gw
set_env "$f" HS_WEB_SOCKET_DIR /run/jdy2-hs/web
set_env "$f" HS_DB_SOCKET_DIR /run/jdy2-hs/db
set_env "$f" HS_DB_HOST 127.0.0.1
set_env "$f" HS_DB_ADMIN_USER "$HS_DB_ADMIN"
merge_env_key "$f" HS_DB_ADMIN_PASS "$JDY2_HS_DB_ADMIN_PASS"
merge_env_key "$f" HS_BRIDGE_TOKEN "$JDY2_HS_BRIDGE_TOKEN"
set_env "$f" ATOMIC_COMPANY_URL "http://127.0.0.1:9207"
set_env "$f" ATOMIC_USERS_URL "http://127.0.0.1:9206"
# 企业 AI 额度：模型调用记进 ai-service 的账本 + 开始前判额。内部口令与 apply-overlay.sh 同源（jdy2.conf 的 JDY2_AI_INTERNAL_TOKEN，08-ai-service.sh 生成；值不回显）
set_env "$f" ATOMIC_AI_URL "http://127.0.0.1:${JDY2_AI_PORT:-9213}"
if [[ -n "${JDY2_AI_INTERNAL_TOKEN:-}" ]]; then
  merge_env_key "$f" AI_INTERNAL_TOKEN "$JDY2_AI_INTERNAL_TOKEN"; log "AI 额度账本：已接 ai-service 内部口令"
  # 先「只计量不拦截」拿第 4 批真跑的成本分布（行动计划 §4.4）；要开闸在 jdy2.conf 写 JDY2_HS_QUOTA_ENFORCE=true 重跑本脚本
  set_env "$f" HS_QUOTA_ENFORCE "${JDY2_HS_QUOTA_ENFORCE:-false}"
else
  warn "$JDY2_CONF 里没有 JDY2_AI_INTERNAL_TOKEN（先跑 08-ai-service.sh），写死系统将不记账、不判额"
fi
merged=0; skipped=0
if [[ -f "$HS_SECRETS" ]]; then
  while IFS= read -r line || [[ -n "$line" ]]; do
    line="${line%$'\r'}"
    [[ "$line" =~ ^[[:space:]]*([A-Z0-9_]+)[[:space:]]*=[[:space:]]*(.*)$ ]] || continue
    k="${BASH_REMATCH[1]}"; v="${BASH_REMATCH[2]}"
    v="${v%"${v##*[![:space:]]}"}"                       # 去尾空白
    v="${v#\"}"; v="${v%\"}"; v="${v#\'}"; v="${v%\'}"   # 去成对引号
    if [[ -z "$v" ]]; then skipped=$((skipped+1)); continue; fi
    merge_env_key "$f" "$k" "$v"; merged=$((merged+1))
  done < "$HS_SECRETS"
fi
log ".env.secrets：并入 $merged 个键，跳过 $skipped 个空键（值不回显）"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"

# ---- 3. composer / key / migrate --------------------------------------------------
mkdir -p "$HS_CONSOLE/storage/logs" "$HS_CONSOLE/storage/app/private" "$HS_CONSOLE/storage/framework/"{cache,sessions,views,testing} "$HS_CONSOLE/bootstrap/cache"
log "composer install"
if ! (cd "$HS_CONSOLE" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$HS_CONSOLE" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$HS_CONSOLE" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
# 代码 root 持有只读即可；storage / bootstrap/cache 归运行用户
chown -R root:$RUN_GROUP "$HS_CONSOLE"; chmod -R o-rwx "$HS_CONSOLE"
chown -R "$HS_USER:$RUN_GROUP" "$HS_CONSOLE/storage" "$HS_CONSOLE/bootstrap/cache"
chmod -R u+rwX,g+rwX "$HS_CONSOLE/storage" "$HS_CONSOLE/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then
  chmod 660 "$f"; hs_artisan key:generate --force >/dev/null; chmod 640 "$f"; log "APP_KEY 已生成"
fi
hs_artisan optimize:clear >/dev/null
hs_artisan migrate --force > "$JDY2_LOG/migrate-hardsys.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-hardsys.log"; die "hardsys migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-hardsys.log" || true) 个已执行"
chown -R "$HS_USER:$RUN_GROUP" "$HS_CONSOLE/storage" "$HS_CONSOLE/bootstrap/cache"

# ---- 4. php-fpm 池 + nginx 站点 ---------------------------------------------------
pool="/etc/php-fpm.d/jdy2-$HS_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$HS_NAME  （第二套实例 5174 的写死系统控制面，/opt/jdy2/hardsys/console）
; 运行用户 $HS_USER：rootless podman 沙箱必须由它拉起（uid $HS_UID，已 enable-linger + cgroup 委派）。
; 由 /opt/jdy2/bin/10-hardsys.sh 生成，别手改。
[jdy2-$HS_NAME]
user = $HS_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$HS_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 12
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
request_terminate_timeout = 600s
request_slowlog_timeout = 60s
slowlog = /var/log/php-fpm/jdy2-$HS_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
env[HOME] = /home/$HS_USER
env[XDG_RUNTIME_DIR] = /run/user/$HS_UID
env[DBUS_SESSION_BUS_ADDRESS] = "unix:path=/run/user/$HS_UID/bus"
env[PATH] = /usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$HS_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 512M
php_admin_value[max_execution_time] = 600
php_admin_value[upload_max_filesize] = 60M
php_admin_value[post_max_size] = 60M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$HS_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$HS_NAME.sock ]] || die "池 jdy2-$HS_NAME socket 没起来"

site="/etc/nginx/conf.d/jdy2-$HS_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$HS_NAME → php-fpm 池 jdy2-$HS_NAME（第二套实例的写死系统控制面，仅本机可达）
# 对外入口后续由 5174 前端站点 / 网关 8081 透传；本站点自身不监听公网。
# 由 /opt/jdy2/bin/10-hardsys.sh 生成，别手改。
upstream jdy2_${HS_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$HS_NAME.sock;
    keepalive 8;
}
server {
    listen 127.0.0.1:$HS_PORT;
    server_name _;
    root $HS_CONSOLE/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$HS_NAME.access.log main;
    error_log  /var/log/nginx/jdy2-$HS_NAME.error.log warn;
    client_max_body_size 60m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${HS_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${HS_NAME}_fpm; }
    # 沙箱 SDK 通道只走下面那个 unix socket 站点；TCP 站点上一律 404（控制面中间件还会再查 HS_INTERNAL_CHANNEL）
    location ^~ /internal/ { return 404; }
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${HS_NAME}_fpm;
        fastcgi_keep_conn on;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    600s;
        fastcgi_read_timeout    600s;
        fastcgi_buffering off;
        fastcgi_request_buffering off;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}

# 沙箱 → 平台 SDK 通道：只监听 unix socket（bind-mount 进容器，容器没有网络），只放行 /internal/*，
# 并以 fastcgi 参数 HS_INTERNAL_CHANNEL=1 告诉控制面「这是内部通道」（ServiceAccountAuth 据此放行）。
server {
    listen unix:/run/jdy2-hs/gw/gateway.sock;
    server_name hs-gw;
    root $HS_CONSOLE/public;
    access_log /var/log/nginx/jdy2-$HS_NAME-internal.access.log main;
    error_log  /var/log/nginx/jdy2-$HS_NAME-internal.error.log warn;
    client_max_body_size 8m;
    gzip off;
    location ^~ /internal/ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;
        fastcgi_param SCRIPT_NAME     /index.php;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_param HS_INTERNAL_CHANNEL 1;
        fastcgi_pass jdy2_${HS_NAME}_fpm;
        fastcgi_keep_conn on;
        fastcgi_connect_timeout 5s;
        fastcgi_read_timeout 30s;
        fastcgi_send_timeout 30s;
        fastcgi_hide_header X-Powered-By;
    }
    location / { return 404; }
}
EOF

# ---- 4b. 运行时目录（tmpfiles）+ MySQL unix socket 中继（systemd-socket-proxyd）------------
#   /run/jdy2-hs/gw   nginx 监听 gateway.sock（nginx 自己 chmod 666）；容器挂 /run/hs/gw（ro）
#   /run/jdy2-hs/db   jdy2-hs-dbrelay.socket 监听 mysql.sock（0600 jdy2-hs）→ 127.0.0.1:3306；容器挂 /run/hs/db（ro）
#   /run/jdy2-hs/web  控制面（jdy2-hs）为每套系统建 {slug}/，容器里 socat 在其中建 app.sock；nginx 反代它
tf=/etc/tmpfiles.d/jdy2-hs.conf; guard_path "$tf"
cat > "$tf" <<EOF
# jdy2 写死系统（hardsys）运行时目录；由 /opt/jdy2/bin/10-hardsys.sh 生成
d /run/jdy2-hs      0755 root     root  -
d /run/jdy2-hs/gw   0755 root     root  -
d /run/jdy2-hs/db   0755 root     root  -
d /run/jdy2-hs/web  0755 $HS_USER $RUN_GROUP -
EOF
systemd-tmpfiles --create "$tf"
PROXYD=/usr/lib/systemd/systemd-socket-proxyd
[[ -x "$PROXYD" ]] || PROXYD=$(command -v systemd-socket-proxyd || true)
[[ -n "$PROXYD" && -x "$PROXYD" ]] || die "没有 systemd-socket-proxyd（dnf install systemd 应自带）"
u=/etc/systemd/system/jdy2-hs-dbrelay.socket; guard_path "$u"
cat > "$u" <<EOF
# jdy2 写死系统：沙箱里的 MySQL 连接经此 unix socket 中继到 127.0.0.1:3306（容器无网络）。
# 只有 $HS_USER（= 容器内 uid 10001，--userns keep-id）能连；库账号本身还有密码且只对自己的库有权。
# 由 /opt/jdy2/bin/10-hardsys.sh 生成，别手改。
[Unit]
Description=jdy2 hardsys MySQL relay socket

[Socket]
ListenStream=/run/jdy2-hs/db/mysql.sock
SocketUser=$HS_USER
SocketGroup=$RUN_GROUP
SocketMode=0600
DirectoryMode=0755
Backlog=128

[Install]
WantedBy=sockets.target
EOF
u=/etc/systemd/system/jdy2-hs-dbrelay.service; guard_path "$u"
cat > "$u" <<EOF
# 见 jdy2-hs-dbrelay.socket；空闲 10 分钟自动退出，下一次连接再被 socket 激活。
[Unit]
Description=jdy2 hardsys MySQL relay (socket -> 127.0.0.1:3306)
Requires=jdy2-hs-dbrelay.socket
After=jdy2-hs-dbrelay.socket

[Service]
ExecStart=$PROXYD --exit-idle-time=10min 127.0.0.1:3306
PrivateTmp=yes
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
EOF
systemctl daemon-reload
systemctl enable --now jdy2-hs-dbrelay.socket >/dev/null 2>&1 || die "jdy2-hs-dbrelay.socket 起不来"
[[ -S /run/jdy2-hs/db/mysql.sock ]] || die "/run/jdy2-hs/db/mysql.sock 没出现"
log "MySQL 中继 socket 就绪：$(stat -c '%U:%G %a' /run/jdy2-hs/db/mysql.sock) /run/jdy2-hs/db/mysql.sock"

# ---- 4c. 5174 前端站点的 /hs/ 入口（被 jdy2-front.conf include） --------------------------
#   /hs/{slug}/_hs/enter|logout → 控制面（换 cookie / 注销）
#   /hs/{slug}/**               → auth_request 控制面 /_hs/auth → 200 则带签名身份头 proxy_pass 到 X-HS-Upstream（unix:…/app.sock）
nginx -V 2>&1 | grep -q 'http_auth_request_module' || die "nginx 没编译 http_auth_request_module，/hs/ 入口做不了"
inc=/etc/nginx/conf.d/jdy2-hs-front.inc; guard_path "$inc"
cat > "$inc" <<EOF
    # ---- 写死系统（hardsys）入口；由 /opt/jdy2/bin/10-hardsys.sh 生成，别手改 ----
    location = /_hs/auth {
        internal;
        proxy_pass http://127.0.0.1:$HS_PORT/_hs/auth;
        proxy_http_version 1.1;
        proxy_pass_request_body off;
        proxy_set_header Content-Length "";
        proxy_set_header Connection "";
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Original-URI \$request_uri;
        proxy_set_header X-Original-Method \$request_method;
        proxy_connect_timeout 3s;
        proxy_read_timeout 10s;
    }
    location @hs_unavailable {
        default_type application/json;
        add_header Cache-Control no-store always;
        return 503 '{"code":"HS_UNAVAILABLE","message":"系统未部署或暂不可用"}';
    }
    # 写死系统工作台 API（网关透传到控制面）：PUT 计划书 Markdown → AI 回填 JSON 实测 2~5 分钟，
    # 通用 /api 的 300 s 不够；^~ 前缀优先于 jdy2-front.conf 里的 ~ ^/(api|…) 正则
    location ^~ /api/v1/hardsys/ {
        proxy_pass http://127.0.0.1:$GW_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host \$host:\$server_port;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host \$host:\$server_port;
        proxy_set_header Connection "";
        proxy_read_timeout 600s;
        proxy_send_timeout 600s;
        proxy_buffering off;
        proxy_request_buffering off;
        client_max_body_size 20m;
    }
    location ^~ /hs/ {
        location ~ "^/hs/[a-z][a-z0-9-]{1,19}/_hs/(enter|logout)\$" {
            proxy_pass http://127.0.0.1:$HS_PORT;
            proxy_http_version 1.1;
            proxy_set_header Connection "";
            proxy_set_header Host \$host:\$server_port;
            proxy_set_header X-Real-IP \$remote_addr;
            proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
            proxy_set_header X-Forwarded-Proto \$scheme;
            proxy_redirect off;
        }
        # 第 3 批：设计级原型静态入口 /hs/{slug}/_proto/ → workspaces/{slug}/proto/current（vite 产物，hash 路由）
        # 同一张会话 cookie（Path=/hs/{slug}），auth 子请求看到 /_proto/ 只验 cookie、不要求系统已部署。
        location ~ "^/hs/[a-z][a-z0-9-]{1,19}/_proto\$" { return 301 \$uri/; }
        location ~ "^/hs/(?<pslug>[a-z][a-z0-9-]{1,19})/_proto/\$" {
            auth_request /_hs/auth;
            error_page 500 = @hs_unavailable;
            alias $HS_ROOT/workspaces/\$pslug/proto/current/;
            index index.html;
        }
        location ~ "^/hs/(?<pslug>[a-z][a-z0-9-]{1,19})/_proto/index\.html\$" {
            auth_request /_hs/auth;
            error_page 500 = @hs_unavailable;
            alias $HS_ROOT/workspaces/\$pslug/proto/current/index.html;
            add_header Cache-Control "no-store" always;
            add_header X-Frame-Options "SAMEORIGIN" always;
        }
        location ~ "^/hs/(?<pslug>[a-z][a-z0-9-]{1,19})/_proto/(?<pfile>[A-Za-z0-9._/-]+)\$" {
            auth_request /_hs/auth;
            error_page 500 = @hs_unavailable;
            alias $HS_ROOT/workspaces/\$pslug/proto/current/\$pfile;
            add_header Cache-Control "private, max-age=3600" always;
        }
        location ~ ^/hs/ {
            auth_request /_hs/auth;
            auth_request_set \$hs_upstream \$upstream_http_x_hs_upstream;
            auth_request_set \$hs_user     \$upstream_http_x_hs_user;
            auth_request_set \$hs_company  \$upstream_http_x_hs_company;
            auth_request_set \$hs_name     \$upstream_http_x_hs_name;
            auth_request_set \$hs_level    \$upstream_http_x_hs_level;
            auth_request_set \$hs_depts    \$upstream_http_x_hs_depts;
            auth_request_set \$hs_primary  \$upstream_http_x_hs_primary_dept;
            auth_request_set \$hs_ts       \$upstream_http_x_hs_ts;
            auth_request_set \$hs_sign     \$upstream_http_x_hs_sign;
            # auth 子请求回 404 / 503（系统不存在 / 未部署）时 nginx 视为 500 → 统一成 503 JSON；401 / 403 原样回浏览器
            error_page 500 = @hs_unavailable;
            proxy_pass http://\$hs_upstream;
            proxy_http_version 1.1;
            proxy_set_header Connection "";
            proxy_set_header Host \$host;
            proxy_set_header X-Real-IP \$remote_addr;
            proxy_set_header X-Forwarded-Proto \$scheme;
            # 平台会话 cookie / 登录态不进沙箱；沙箱只认下面签过名的身份头
            proxy_set_header Cookie "";
            proxy_set_header Authorization "";
            proxy_set_header X-HS-User \$hs_user;
            proxy_set_header X-HS-Company \$hs_company;
            proxy_set_header X-HS-Name \$hs_name;
            proxy_set_header X-HS-Level \$hs_level;
            proxy_set_header X-HS-Depts \$hs_depts;
            proxy_set_header X-HS-Primary-Dept \$hs_primary;
            proxy_set_header X-HS-Ts \$hs_ts;
            proxy_set_header X-HS-Sign \$hs_sign;
            proxy_connect_timeout 5s;
            proxy_read_timeout 120s;
            proxy_send_timeout 120s;
            proxy_buffering off;
            proxy_request_buffering off;
            client_max_body_size 20m;
        }
    }
EOF
front=/etc/nginx/conf.d/jdy2-front.conf
if [[ -f "$front" ]] && ! grep -q 'jdy2-hs-front.inc' "$front"; then
  warn "$front 还没 include jdy2-hs-front.inc（04-fpm-nginx.sh 是旧版）；重跑 04-fpm-nginx.sh 后 /hs/ 入口才生效"
fi
nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
systemctl reload nginx; sleep 1
[[ -S /run/jdy2-hs/gw/gateway.sock ]] || die "/run/jdy2-hs/gw/gateway.sock 没出现（nginx 内部站点没起来）"
log "网关内部 socket 就绪：$(stat -c '%U:%G %a' /run/jdy2-hs/gw/gateway.sock) /run/jdy2-hs/gw/gateway.sock"

# ---- 4d. 沙箱运行时镜像（以 jdy2-hs 身份 build，rootless 镜像仓在它名下）---------------------
#   本地源 hardsys/base-kit/runtime → 服务器 $HS_ROOT/base-kit/runtime（push-dir 带上来）
#   已有镜像且未指定 HS_BUILD_IMAGE=1 时跳过；Dockerfile 变了就 HS_BUILD_IMAGE=1 bash 10-hardsys.sh
HS_IMAGE=localhost/jdy2-hs-runtime:php8.3
hs_podman() {   # 先 cd /：runuser 继承 root 的 cwd（/root），jdy2-hs 进不去会报 cannot chdir
  (cd / && runuser -u "$HS_USER" -- env HOME="/home/$HS_USER" XDG_RUNTIME_DIR="/run/user/$HS_UID" DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$HS_UID/bus" podman "$@")
}
if [[ -f "$HS_ROOT/base-kit/runtime/Dockerfile" ]]; then
  if [[ "${HS_BUILD_IMAGE:-0}" == 1 ]] || ! hs_podman image exists "$HS_IMAGE"; then
    log "podman build $HS_IMAGE（首次要拉 php:8.3-cli-alpine，几分钟）"
    chown -R root:$RUN_GROUP "$HS_ROOT/base-kit"; chmod -R g+rX,o-rwx "$HS_ROOT/base-kit"
    (hs_podman build --pull=newer -t "$HS_IMAGE" "$HS_ROOT/base-kit/runtime" 2>&1 | tail -5) || die "镜像构建失败"
  fi
  log "运行时镜像：$(hs_podman image inspect "$HS_IMAGE" --format '{{.Id}}' 2>/dev/null | cut -c1-12)（$HS_IMAGE）"
else
  warn "没有 $HS_ROOT/base-kit/runtime/Dockerfile，跳过镜像构建（push-dir 时带上 base-kit/runtime）"
fi
# 工作区由 root 推上来，容器以 jdy2-hs 读 → 统一归属。
# 工作区目录本身要 o+rX：rootless 容器里 crun 以「用户命名空间的 root」（= 宿主 subuid）去开 /app 下的挂载点（/app/storage），
# 目录不对 other 开放会 Permission denied。工作区里没有密钥（{slug}.env 单独在 workspaces/ 根下，0600）。
chown -R "$HS_USER:$RUN_GROUP" "$HS_ROOT/workspaces"; chmod 770 "$HS_ROOT/workspaces"
find "$HS_ROOT/workspaces" -mindepth 1 -maxdepth 1 -type d -exec chmod -R a+rX {} \; 2>/dev/null || true
find "$HS_ROOT/workspaces" -maxdepth 1 -name '*.env' -exec chmod 600 {} \; 2>/dev/null || true

# ---- 4e. 队列 worker（第 2 批：AI 产品经理的长任务 RunPmJob 在队列 hardsys 里跑）------------------
#   cron 每分钟拉起 + flock 单实例；以 jdy2-hs 跑（将来沙箱构建也在队列里，要 rootless podman 的环境变量）；
#   --max-time 3500 到点自退，下一分钟再起（顺带吃到新代码）；--timeout 7200 对齐 BuildPrototypeJob::$timeout
#   （第 3 批实测 8 页原型首轮 35 分钟 + 一轮修正 25 分钟，3600 不够）；DB_QUEUE_RETRY_AFTER 必须大于 --timeout。
worker="$JDY2_BIN/hs-worker.sh"; guard_path "$worker"
cat > "$worker" <<EOF
#!/usr/bin/env bash
# jdy2 写死系统（hardsys）队列 worker。由 /etc/cron.d/jdy2-hs-worker 每分钟拉起；flock 保证单实例。
# 由 /opt/jdy2/bin/10-hardsys.sh 生成，别手改。
export HOME=/home/$HS_USER XDG_RUNTIME_DIR=/run/user/$HS_UID DBUS_SESSION_BUS_ADDRESS=unix:path=/run/user/$HS_UID/bus
cd $HS_CONSOLE || exit 1
exec flock -n $JDY2_ROOT/run/hs-worker.lock \\
  /usr/bin/php -d memory_limit=1024M $HS_CONSOLE/artisan queue:work database --queue=hardsys --sleep=3 --tries=1 --timeout=7200 --max-jobs=20 --max-time=3500 \\
  >> $JDY2_LOG/hs-worker.log 2>&1
EOF
chmod 755 "$worker"
cron="/etc/cron.d/jdy2-hs-worker"; guard_path "$cron"
cat > "$cron" <<EOF
# jdy2（5174）写死系统队列 worker —— 每分钟确保有一个在跑（flock 单实例），以 $HS_USER 身份。现网无对应单元。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * $HS_USER $worker
EOF
chmod 644 "$cron"
install -d -o $RUN_USER -g $RUN_GROUP -m 775 "$JDY2_ROOT/run"   # 锁文件目录；jdy2-hs 在 $RUN_GROUP 组里，775 可写
touch "$JDY2_LOG/hs-worker.log"; chown "$HS_USER:$RUN_GROUP" "$JDY2_LOG/hs-worker.log"
# 代码刚更新：让正在跑的 worker 处理完当前任务后退出，下一分钟 cron 拉起新的
hs_artisan queue:restart >/dev/null 2>&1 || true
# 立刻拉一次，不等下一分钟；如果已有在跑的，flock 直接退出
setsid -f runuser -u "$HS_USER" -- "$worker" </dev/null >/dev/null 2>&1 || true
sleep 2
log "队列 worker：$(pgrep -u "$HS_USER" -f "$HS_CONSOLE/artisan queue:work" | wc -l) 个进程（日志 $JDY2_LOG/hs-worker.log）"

# ---- 4f. 第 3 批：设计级原型的构建 / 截图依赖（全部在 jdy2-hs 名下，不装系统包）-----------------
#   - base-kit/web 的 node_modules：原型工作区 symlink 过来，宿主 pnpm 直接 vue-tsc + vite build（不进容器、不需要网络）
#   - tools/shoot：playwright-core + shoot.mjs，只读挂进 Playwright 官方镜像（带 Chromium）里跑截图
#   - 镜像 mcr.microsoft.com/playwright:v1.49.0-noble（2.5 GB）：直连 mcr 在国内只有 ~120 KB/s（4 小时+），
#     默认走 DaoCloud 镜像站 mcr.m.daocloud.io/playwright:<tag>（≈2 MB/s，十几分钟）拉下来再 tag 成官方名，代码里只认官方名。
#     HS_SHOT_IMAGE_MIRROR= 置空则直连；HS_PULL_SHOT_IMAGE=0 跳过拉取。
#   npm 源默认 npmmirror；HS_NPM_REGISTRY= 可改。pnpm 要在 PATH 里（node 22 自带 corepack 也行）。
HS_SHOT_IMAGE=${HS_SHOT_IMAGE:-mcr.microsoft.com/playwright:v1.49.0-noble}
HS_SHOT_IMAGE_MIRROR=${HS_SHOT_IMAGE_MIRROR-mcr.m.daocloud.io/playwright:${HS_SHOT_IMAGE##*:}}
HS_NPM_REGISTRY=${HS_NPM_REGISTRY:-https://registry.npmmirror.com}
PNPM_BIN=$(command -v pnpm || true)
hs_run() {   # 以 jdy2-hs 身份在指定目录跑命令：hs_run <dir> <cmd...>
  local d="$1"; shift
  (cd "$d" && runuser -u "$HS_USER" -- env HOME="/home/$HS_USER" PATH="$PATH" XDG_RUNTIME_DIR="/run/user/$HS_UID" \
    DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$HS_UID/bus" npm_config_registry="$HS_NPM_REGISTRY" CI=1 "$@" </dev/null)
}
if [[ -z "$PNPM_BIN" ]]; then
  warn "找不到 pnpm，跳过原型依赖安装（原型构建会失败）"
else
  install -d -o "$HS_USER" -g "$RUN_GROUP" -m 750 "/home/$HS_USER/.local/share/pnpm" "/home/$HS_USER/.cache" 2>/dev/null || true
  if [[ -f "$HS_ROOT/base-kit/web/package.json" ]]; then
    # 推上来的文件是 root 的；pnpm 要在 web/ 下建 node_modules，整个 web/ 归 jdy2-hs（只读给 nginx 组没意义，这里不是站点根）
    chown -R "$HS_USER:$RUN_GROUP" "$HS_ROOT/base-kit/web"; chmod -R u+rwX,g+rX,o-rwx "$HS_ROOT/base-kit/web"
    if [[ ! -d "$HS_ROOT/base-kit/web/node_modules/.pnpm" ]] || [[ "$HS_ROOT/base-kit/web/pnpm-lock.yaml" -nt "$HS_ROOT/base-kit/web/node_modules/.modules.yaml" ]]; then
      log "pnpm install base-kit/web（jdy2-hs，$HS_NPM_REGISTRY）"
      (hs_run "$HS_ROOT/base-kit/web" "$PNPM_BIN" install --frozen-lockfile --prefer-offline 2>&1 | tail -5) || die "base-kit/web pnpm install 失败"
    fi
    log "base-kit/web：vite $(hs_run "$HS_ROOT/base-kit/web" "$PNPM_BIN" exec vite --version 2>/dev/null | tail -1)，vue-tsc $(hs_run "$HS_ROOT/base-kit/web" "$PNPM_BIN" exec vue-tsc --version 2>/dev/null | tail -1 | awk '{print $NF}')"
  else
    warn "没有 $HS_ROOT/base-kit/web/package.json，跳过（push-dir 时带上 base-kit/web）"
  fi
  if [[ -f "$HS_ROOT/tools/shoot/package.json" ]]; then
    chown -R "$HS_USER:$RUN_GROUP" "$HS_ROOT/tools"; chmod -R u+rwX,g+rX,o+rX "$HS_ROOT/tools"   # 容器里以 uid 1000 读，o+rX 保险
    if [[ ! -d "$HS_ROOT/tools/shoot/node_modules/playwright-core" ]]; then
      log "pnpm install tools/shoot（playwright-core，不下载浏览器）"
      (hs_run "$HS_ROOT/tools/shoot" "$PNPM_BIN" install --prefer-offline 2>&1 | tail -5) || die "tools/shoot pnpm install 失败"
    fi
    # pnpm 的 node_modules 是符号链接到 .pnpm/，容器只挂 tools/shoot 一个目录，链接目标在挂载内，没问题
    log "tools/shoot：playwright-core $(hs_run "$HS_ROOT/tools/shoot" node -p "require('playwright-core/package.json').version" 2>/dev/null | tail -1)"
  else
    warn "没有 $HS_ROOT/tools/shoot/package.json，跳过（push-dir 时带上 tools/shoot）"
  fi
fi
if [[ "${HS_PULL_SHOT_IMAGE:-1}" == 1 ]]; then
  if hs_podman image exists "$HS_SHOT_IMAGE"; then
    log "截图镜像已存在：$HS_SHOT_IMAGE"
  elif [[ -n "$HS_SHOT_IMAGE_MIRROR" ]]; then
    log "podman pull $HS_SHOT_IMAGE_MIRROR（镜像站，2.5 GB，十几分钟）→ tag 为 $HS_SHOT_IMAGE"
    if (hs_podman pull -q "$HS_SHOT_IMAGE_MIRROR" 2>&1 | tail -3) && hs_podman tag "$HS_SHOT_IMAGE_MIRROR" "$HS_SHOT_IMAGE"; then
      log "截图镜像就绪：$(hs_podman images --format '{{.Repository}}:{{.Tag}} {{.Size}}' | grep -F "$HS_SHOT_IMAGE" | head -1)"
    else
      warn "镜像站拉取失败（原型会在截图步失败）；可 HS_SHOT_IMAGE_MIRROR= 直连重试或手工 pull 后 tag"
    fi
  else
    log "podman pull $HS_SHOT_IMAGE（直连 mcr，国内很慢）"
    (hs_podman pull -q "$HS_SHOT_IMAGE" 2>&1 | tail -3) || warn "截图镜像拉取失败（原型会在截图步失败）；稍后重跑或手工 pull"
  fi
fi
# 原型产物给 nginx 直出：workspaces/{slug}/proto/** 要对 nginx 可读（jdy2-hs 建目录时也会 chmod；这里兜底）
find "$HS_ROOT/workspaces" -mindepth 2 -maxdepth 2 -type d -name proto -exec chmod -R a+rX {} \; 2>/dev/null || true
mkdir -p "$HS_ROOT/proto/baseline"; chown -R "$HS_USER:$RUN_GROUP" "$HS_ROOT/proto"; chmod -R u+rwX,g+rX,o-rwx "$HS_ROOT/proto"
log "原型基线截图：$(ls "$HS_ROOT/proto/baseline"/*.png 2>/dev/null | wc -l) 张（list / form / board，可选）"

# ---- 4g. 第 4 批 a：代码生成流水线的依赖（jdy2-hs 名下）-------------------------------------
#   - base-kit/vendor：composer install **带 dev**（pint / phpunit 给自检用），归 jdy2-hs；每个版本工作区 cp -al 硬链接过去
#     （symlink 不行：容器把 /app 只读挂进去，链接目标在挂载外；硬链接要同一文件系统 → 都在 $HS_ROOT 下）
#   - git：装配步 git init / commit，版本回溯用；允许 dnf install git
#   - samples/：后端生成的范例（push-dir 带上来）
#   - HS_PHP_BIN / HS_GIT_BIN 写绝对路径：队列 worker 的 PATH 不一定全
if ! command -v git >/dev/null 2>&1; then
  log "dnf install git"
  (dnf install -y -q git 2>&1 | tail -2) || warn "git 安装失败（流水线装配步会失败）"
fi
GIT_BIN=$(command -v git || true); PHP_BIN=$(command -v php || true)
[[ -n "$GIT_BIN" ]] && set_env "$f" HS_GIT_BIN "$GIT_BIN"
[[ -n "$PHP_BIN" ]] && set_env "$f" HS_PHP_BIN "$PHP_BIN"
set_env "$f" HS_BASE_KIT "$HS_ROOT/base-kit"
set_env "$f" HS_SAMPLES_PATH "$HS_ROOT/samples"
chmod 640 "$f"; chown root:$RUN_GROUP "$f"
if [[ -f "$HS_ROOT/base-kit/composer.json" ]]; then
  # 推上来的是 root 的文件；composer 要在 base-kit/ 下写 vendor 与 bootstrap/cache → 整个 base-kit 归 jdy2-hs（镜像构建只读 runtime/，不受影响）
  # push-dir 排除了 bootstrap/cache 与 storage：这里补目录（package:discover 要写 packages.php；artisan 启动要 storage/framework）
  mkdir -p "$HS_ROOT/base-kit/bootstrap/cache" "$HS_ROOT/base-kit/storage/logs" "$HS_ROOT/base-kit/storage/app" "$HS_ROOT/base-kit/storage/framework/"{cache/data,sessions,views,testing}
  chown -R "$HS_USER:$RUN_GROUP" "$HS_ROOT/base-kit"; chmod -R u+rwX,g+rX,o-rwx "$HS_ROOT/base-kit"
  COMPOSER_BIN=$(command -v composer || true)
  if [[ -z "$COMPOSER_BIN" ]]; then
    warn "找不到 composer，跳过 base-kit/vendor（流水线装配步会失败）"
  elif [[ ! -f "$HS_ROOT/base-kit/vendor/bin/pint" || ! -f "$HS_ROOT/base-kit/vendor/bin/phpunit" || "$HS_ROOT/base-kit/composer.lock" -nt "$HS_ROOT/base-kit/vendor/autoload.php" ]]; then
    log "composer install base-kit（带 dev，jdy2-hs）"
    install -d -o "$HS_USER" -g "$RUN_GROUP" -m 750 "/home/$HS_USER/.composer"
    hs_composer() { hs_run "$HS_ROOT/base-kit" env COMPOSER_HOME="/home/$HS_USER/.composer" COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 "$COMPOSER_BIN" "$@"; }
    # 注意：aliyun 镜像缺 dist 时 composer 会回退 git clone github（国内 ~100 KB/s，pint 一个包就要半小时）；
    # 等不起就 Ctrl-C，把本地 base-kit/vendor 用 push-dir 推上来（lock 锁的 platform php 8.2，跨机可用），重跑本脚本会跳过安装
    if ! (hs_composer install --prefer-dist --no-progress 2>&1 | tail -3); then
      hs_composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/ >/dev/null 2>&1 || true
      (hs_composer install --prefer-dist --no-progress 2>&1 | tail -5) || die "base-kit composer install 失败"
    fi
  fi
  # vendor 也可能是本地 push 上来的（国内 composer 回退 git clone github 太慢时）：补 bootstrap/cache/packages.php（WorkspaceInspector 要）
  if [[ -f "$HS_ROOT/base-kit/vendor/autoload.php" && ! -f "$HS_ROOT/base-kit/bootstrap/cache/packages.php" ]]; then
    (hs_run "$HS_ROOT/base-kit" "$PHP_BIN" artisan package:discover --ansi 2>&1 | tail -2) || warn "base-kit package:discover 失败"
  fi
  [[ -f "$HS_ROOT/base-kit/vendor/bin/pint" && -f "$HS_ROOT/base-kit/vendor/bin/phpunit" && -f "$HS_ROOT/base-kit/bootstrap/cache/packages.php" ]] \
    && log "base-kit/vendor：pint $(hs_run "$HS_ROOT/base-kit" "$PHP_BIN" vendor/bin/pint --version 2>/dev/null | tail -1 | awk '{print $NF}')，phpunit $(hs_run "$HS_ROOT/base-kit" "$PHP_BIN" vendor/bin/phpunit --version 2>/dev/null | head -1 | awk '{print $2}')" \
    || warn "base-kit/vendor 不完整（缺 pint / phpunit / bootstrap/cache/packages.php）"
  # base-kit/web 归属已在 4f 处理；node_modules 由原型 / 流水线工作区 symlink
else
  warn "没有 $HS_ROOT/base-kit/composer.json，跳过（push-dir 时带上 base-kit）"
fi
if [[ -d "$HS_ROOT/samples" ]]; then
  chown -R "$HS_USER:$RUN_GROUP" "$HS_ROOT/samples"; chmod -R u+rwX,g+rX,o-rwx "$HS_ROOT/samples"
  log "samples：$(ls -d "$HS_ROOT"/samples/*/ 2>/dev/null | wc -l) 套范例"
else
  warn "没有 $HS_ROOT/samples（后端生成少了范例，质量会差一些）"
fi
# 代码工作区 workspaces/{slug}/src/v{n}：容器以 uid 10001（= jdy2-hs）只读挂 /app，jdy2-hs 自己写的文件天然可读；这里只兜底目录位
find "$HS_ROOT/workspaces" -mindepth 2 -maxdepth 2 -type d -name src -exec chmod a+rx {} \; 2>/dev/null || true
log "代码工作区：$(find "$HS_ROOT/workspaces" -mindepth 3 -maxdepth 3 -type d -path '*/src/v*' 2>/dev/null | wc -l) 个版本目录"
# 上面补了 .env 键，让 worker 处理完手头任务后重启一次读到新值（cron 下一分钟拉起）
hs_artisan queue:restart >/dev/null 2>&1 || true

# ---- 5. 健康 ----------------------------------------------------------------------
log "健康：/up=$(http_code "http://127.0.0.1:$HS_PORT/up") /healthz=$(http_code "http://127.0.0.1:$HS_PORT/healthz") /api/v1/hardsys/ping=$(http_code "http://127.0.0.1:$HS_PORT/api/v1/hardsys/ping")"
log "healthz：$(curl -s -m 10 "http://127.0.0.1:$HS_PORT/healthz" | head -c 900)"
if [[ "${HS_SMOKE:-0}" == 1 ]]; then
  log "hs:sandbox-smoke（以 $HS_USER 身份）"
  hs_artisan hs:sandbox-smoke | tail -20 || warn "sandbox-smoke 失败"
fi
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  front 5173=$(http_code http://127.0.0.1:5173/)"
echo JDY2_10_DONE
