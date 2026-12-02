#!/usr/bin/env bash
# 08：AI 微服务（独立部署，不在上游 git 树里）—— /opt/jdy2/ai-service、库 jdy2_newcube_ai、池 jdy2-ai、127.0.0.1:9213、
#     队列 worker（cron + flock，不建 systemd 单元）。幂等，可反复跑（代码更新后重跑即可）。
#     前置：本地 .\push-dir.ps1 -Local ai-service -Remote /opt/jdy2/ai-service -Exclude vendor,node_modules,.env,storage/logs,.git
#     模型 key：从现网 ai-service 的 .env 里只读复制（只复制 AI_PROVIDER / DEEPSEEK_* / ZHIPU_*，不打印、不落日志）。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

AI_ROOT=$JDY2_ROOT/ai-service
AI_PORT=${JDY2_AI_PORT:-9213}
AI_DB=${DB_PREFIX}newcube_ai
AI_NAME=ai
PROD_AI_ENV=/opt/jdy/newcube-master/services/ai-service/.env     # 只读
guard_path "$AI_ROOT"; guard_db "$AI_DB"
[[ -f "$AI_ROOT/artisan" ]] || die "缺 $AI_ROOT（先 push-dir）"

# ---- 0. jdy2.conf：内部令牌 / 端口 ------------------------------------------------
if ! grep -qE '^JDY2_AI_INTERNAL_TOKEN=.+' "$JDY2_CONF"; then
  printf 'JDY2_AI_INTERNAL_TOKEN=%s\n' "$(openssl rand -hex 24)" >> "$JDY2_CONF"
  log "已生成 AI 内部令牌（存于 $JDY2_CONF）"
fi
grep -qE '^JDY2_AI_PORT=' "$JDY2_CONF" || printf 'JDY2_AI_PORT=%s\n' "$AI_PORT" >> "$JDY2_CONF"
chmod 600 "$JDY2_CONF"
load_conf
# 与 users/company-service 共享的内部口令（上游 9a87983b 起 GET /companies/{id} 要 Bearer，报告封面取企业名改走 internal summary）
ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN

# ---- 1. 数据库 --------------------------------------------------------------------
mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$AI_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
log "库 $AI_DB 就绪"

# ---- 2. .env ----------------------------------------------------------------------
f="$AI_ROOT/.env"
[[ -f "$f" ]] || cp "$AI_ROOT/.env.example" "$f"
set_env "$f" APP_NAME jdy2-ai
set_env "$f" APP_ENV production
set_env "$f" APP_DEBUG false
set_env "$f" APP_TIMEZONE Asia/Shanghai
set_env "$f" APP_URL "http://127.0.0.1:$AI_PORT"
set_env "$f" LOG_CHANNEL daily
set_env "$f" LOG_LEVEL info
set_env "$f" SERVICE_PORT "$AI_PORT"
set_env "$f" SERVICE_HOST 127.0.0.1
set_env "$f" NACOS_REGISTER_ENABLED false
set_env "$f" NACOS_SERVER_ADDR ""
set_env "$f" NACOS_SERVICE_IP 127.0.0.1
set_env "$f" NACOS_SERVICE_PORT "$AI_PORT"
set_env "$f" DB_CONNECTION mysql
set_env "$f" DB_HOST 127.0.0.1
set_env "$f" DB_PORT 3306
set_env "$f" DB_DATABASE "$AI_DB"
set_env "$f" DB_USERNAME "$DB_USER"
set_env "$f" DB_PASSWORD "$JDY2_DB_PASS"
set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
set_env "$f" CACHE_STORE file
set_env "$f" SESSION_DRIVER file
set_env "$f" QUEUE_CONNECTION database
set_env "$f" ATOMIC_MODE remote
set_env "$f" ATOMIC_USERS_URL http://127.0.0.1:9206
set_env "$f" ATOMIC_COMPANY_URL http://127.0.0.1:9207
set_env "$f" ATOMIC_FORMS_URL http://127.0.0.1:9202
set_env "$f" ATOMIC_WORKFLOW_URL http://127.0.0.1:9203
set_env "$f" ATOMIC_PRINT_URL http://127.0.0.1:9212
set_env "$f" ATOMIC_DATAFACTORY_URL http://127.0.0.1:9210
set_env "$f" DF_APP_ID 1
set_env "$f" AI_SELF_URL "http://127.0.0.1:$AI_PORT"
set_env "$f" AI_INTERNAL_TOKEN "$JDY2_AI_INTERNAL_TOKEN"
set_env "$f" AI_ACL_ENABLED true
# 演示数据：只走 forms / workflow 公开接口 + ai-service 自己的账本表 ai_demo_instances（见 docs/AI微服务接入5174实施记录.md）
set_env "$f" AI_DEMO_DATA_ENABLED true
# 报告 Word 页脚二维码 → 手机端报告页（前端常量路由 /report-view，扫码后先登录）
set_env "$f" AI_REPORT_VIEW_URL "$PUBLIC_BASE/report-view?id={id}"
# AI 小工具（docs/AI小工具实施方案）：抓表单里的图片只允许本站 / OSS 域名；OCR 密钥留空 = 标准证照模板不可选；
# 看图模型：主供应商 DeepSeek 时自动借智谱 glm-4.6v（要有 ZHIPU_API_KEY，由上面「模型 key」一步从现网复制）
set_env "$f" JDY2_PUBLIC_BASE "$PUBLIC_BASE"
oss_pub=$(grep -E '^OSS_PUBLIC_URL=' "$JDY2_BE/backend/.env" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d '"' || true)
[[ -n "$oss_pub" ]] && set_env "$f" OSS_PUBLIC_URL "$oss_pub"
# 表单图片由 oss-service（17）落在本机 local 盘：<公网>/storage/<key> ⇔ services/oss-service/public/storage/<key>，直接读盘不绕 HTTP
[[ -d "$JDY2_BE/services/oss-service/public" ]] && set_env "$f" AI_TOOL_LOCAL_PUBLIC_ROOT "$JDY2_BE/services/oss-service/public"
set_env "$f" AI_TOOL_OCR_POINTS "${JDY2_AI_TOOL_OCR_POINTS:-0.5}"
set_env "$f" TENCENT_OCR_REGION ap-guangzhou
grep -qE '^TENCENT_OCR_SECRET_ID=' "$f" || printf 'TENCENT_OCR_SECRET_ID=\nTENCENT_OCR_SECRET_KEY=\n' >> "$f"
if grep -qE '^JDY2_TENCENT_OCR_SECRET_ID=.+' "$JDY2_CONF"; then
  set_env "$f" TENCENT_OCR_SECRET_ID "$(grep -E '^JDY2_TENCENT_OCR_SECRET_ID=' "$JDY2_CONF" | tail -1 | cut -d= -f2-)"
  set_env "$f" TENCENT_OCR_SECRET_KEY "$(grep -E '^JDY2_TENCENT_OCR_SECRET_KEY=' "$JDY2_CONF" | tail -1 | cut -d= -f2-)"
fi

# 模型 key：只读复制现网的，值不经过终端
if [[ -r "$PROD_AI_ENV" ]]; then
  n=0
  while IFS= read -r line; do
    k="${line%%=*}"; v="${line#*=}"
    [[ -n "$v" ]] || continue
    set_env "$f" "$k" "$v"; n=$((n+1))
  done < <(grep -E '^(AI_PROVIDER|DEEPSEEK_[A-Z_]+|ZHIPU_[A-Z_]+|OPENAI_[A-Z_]+|QWEN_[A-Z_]+)=' "$PROD_AI_ENV")
  log "已从现网 ai-service 复制 $n 个模型配置项（只读）"
else
  warn "读不到 $PROD_AI_ENV，模型 key 需手工填到 $f"
fi
chmod 640 "$f"; chown root:$RUN_GROUP "$f"

# ---- 3. composer / key / migrate / seed ------------------------------------------
log "composer install"
if ! (cd "$AI_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3); then
  composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
  (cd "$AI_ROOT" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
fi
(cd "$AI_ROOT" && php -r 'require "vendor/autoload.php";') || die "composer install 失败"
mkdir -p "$AI_ROOT/storage/logs" "$AI_ROOT/storage/framework/"{cache,sessions,views} "$AI_ROOT/bootstrap/cache"
chown -R $RUN_USER:$RUN_GROUP "$AI_ROOT/storage" "$AI_ROOT/bootstrap/cache"
chmod -R u+rwX,g+rwX "$AI_ROOT/storage" "$AI_ROOT/bootstrap/cache"
if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$AI_ROOT" key:generate --force >/dev/null; log "APP_KEY 已生成"; fi
artisan "$AI_ROOT" optimize:clear >/dev/null
artisan "$AI_ROOT" migrate --force > "$JDY2_LOG/migrate-ai.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-ai.log"; die "ai migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-ai.log" || true) 个已执行"
# 不跑 DatabaseSeeder（它先用 Faker 造测试用户，生产没装 fakerphp），只跑两个结构性 seeder（幂等 upsert）
artisan "$AI_ROOT" db:seed --class=AiPatternSeeder --force 2>&1 | tail -1
artisan "$AI_ROOT" db:seed --class=AiExpertSeeder --force 2>&1 | tail -1
log "专家 $(mysql_jdy2 -N -e "SELECT COUNT(*) FROM $AI_DB.ai_experts" 2>/dev/null || echo '?') 位"
chown -R $RUN_USER:$RUN_GROUP "$AI_ROOT/storage" "$AI_ROOT/bootstrap/cache"

# ---- 4. php-fpm 池 + nginx 站点 ---------------------------------------------------
pool="/etc/php-fpm.d/jdy2-$AI_NAME.conf"; guard_path "$pool"
cat > "$pool" <<EOF
; php-fpm 池：jdy2-$AI_NAME  （第二套实例 5174 的 AI 微服务，/opt/jdy2/ai-service）
; 由 /opt/jdy2/bin/08-ai-service.sh 生成，别手改。
[jdy2-$AI_NAME]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$AI_NAME.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
pm = dynamic
pm.max_children = 16
pm.start_servers = 3
pm.min_spare_servers = 2
pm.max_spare_servers = 6
pm.max_requests = 200
; AI 生成 / SSE 是长请求
request_terminate_timeout = 1800s
request_slowlog_timeout = 60s
slowlog = /var/log/php-fpm/jdy2-$AI_NAME-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$AI_NAME-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 768M
php_admin_value[max_execution_time] = 0
php_admin_value[upload_max_filesize] = 50M
php_admin_value[post_max_size] = 50M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm
for i in $(seq 1 60); do [[ -S /run/php-fpm/jdy2-$AI_NAME.sock ]] && break; sleep 0.5; done
[[ -S /run/php-fpm/jdy2-$AI_NAME.sock ]] || die "池 jdy2-$AI_NAME socket 没起来"

site="/etc/nginx/conf.d/jdy2-$AI_NAME.conf"; guard_path "$site"
cat > "$site" <<EOF
# nginx 站点：jdy2-$AI_NAME → php-fpm 池 jdy2-$AI_NAME（第二套实例的 AI 微服务，仅本机可达，由网关 8081 转发）
# 由 /opt/jdy2/bin/08-ai-service.sh 生成，别手改。
upstream jdy2_${AI_NAME}_fpm {
    server unix:/run/php-fpm/jdy2-$AI_NAME.sock;
    keepalive 8;
}
server {
    listen 127.0.0.1:$AI_PORT;
    server_name _;
    root $AI_ROOT/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$AI_NAME.access.log main;
    error_log  /var/log/nginx/jdy2-$AI_NAME.error.log warn;
    client_max_body_size 50m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${AI_NAME}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${AI_NAME}_fpm; }
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${AI_NAME}_fpm;
        fastcgi_keep_conn on;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    1800s;
        fastcgi_read_timeout    1800s;
        fastcgi_buffering off;
        fastcgi_request_buffering off;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
systemctl reload nginx; sleep 1

# ---- 5. 队列 worker（cron + flock；每分钟确保有且只有一个 worker 在跑） ---------
worker="$JDY2_BIN/ai-worker.sh"; guard_path "$worker"
cat > "$worker" <<EOF
#!/usr/bin/env bash
# jdy2 AI 队列 worker。由 /etc/cron.d/jdy2-ai-worker 每分钟拉起；flock 保证单实例；--max-time 到点自退，下一分钟再起（顺带吃到新代码）。
exec flock -n $JDY2_ROOT/run/ai-worker.lock \\
  /usr/bin/php -d memory_limit=768M $AI_ROOT/artisan queue:work database --sleep=2 --tries=1 --timeout=1800 --max-jobs=50 --max-time=3500 \\
  >> $JDY2_LOG/ai-worker.log 2>&1
EOF
chmod 755 "$worker"
cron="/etc/cron.d/jdy2-ai-worker"; guard_path "$cron"
cat > "$cron" <<EOF
# jdy2（5174）AI 微服务队列 worker —— 每分钟确保有一个在跑（flock 单实例）。现网 jdy-ai-worker(systemd) 与此无关。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * $RUN_USER $worker
EOF
chmod 644 "$cron"
install -d -o $RUN_USER -g $RUN_GROUP -m 755 "$JDY2_ROOT/run"   # nginx 用户写不了 /run，锁文件放这里
touch "$JDY2_LOG/ai-worker.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/ai-worker.log"
# 立刻拉一次，不等下一分钟；如果已有在跑的，flock 直接退出
setsid -f runuser -u $RUN_USER -- "$worker" </dev/null >/dev/null 2>&1 || true
sleep 2

# ---- 6. 健康 ----------------------------------------------------------------------
log "健康：/up=$(http_code "http://127.0.0.1:$AI_PORT/up") /health=$(http_code "http://127.0.0.1:$AI_PORT/health") meta=$(http_code "http://127.0.0.1:$AI_PORT/api/v1/ai/meta")"
log "小工具：表 ai_tools=$(mysql_jdy2 -N -e "SELECT COUNT(*) FROM $AI_DB.ai_tools" 2>/dev/null || echo '?') 看图=$(artisan "$AI_ROOT" tinker --execute 'echo config("tools.vision.provider")."/".(config("tools.vision_model") ?: "未配置");' 2>/dev/null | tail -1) OCR=$(grep -qE '^TENCENT_OCR_SECRET_ID=.+' "$f" && echo 已配 || echo 未配)"
log "worker：$(pgrep -u $RUN_USER -f "$AI_ROOT/artisan queue:work" | wc -l) 个进程"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  ai 9113 /up=$(http_code http://127.0.0.1:9113/up)  jdy-ai-worker=$(systemctl is-active jdy-ai-worker)"
echo JDY2_08_DONE
