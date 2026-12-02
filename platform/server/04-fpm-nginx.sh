#!/usr/bin/env bash
# 04：渲染 jdy2-* php-fpm 池 + nginx 站点（含 5174 前端同源反代；jdy2.conf 有 JDY2_DOMAIN 时再加 443 域名入口 jdy2-domain.conf），校验后优雅 reload。幂等。
#     只写 /etc/php-fpm.d/jdy2-*.conf 与 /etc/nginx/conf.d/jdy2-*.conf；现网 jdy-* 一个字节不碰。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"

render_pool() {   # name port path dbsfx maxc mem
  local name="$1" path="$3" maxc="$5" mem="$6"
  local root="$JDY2_BE/$path"
  local start=$(( maxc / 4 )); (( start < 2 )) && start=2
  local minsp=$(( maxc / 8 )); (( minsp < 1 )) && minsp=1
  local maxsp=$(( maxc / 2 )); (( maxsp < start )) && maxsp=$start
  local f="/etc/php-fpm.d/jdy2-$name.conf"; guard_path "$f"
  # 网关要把 AI 工作台的 SSE（生成流水线最长 ~26 分钟）从 ai-service 一路泵给浏览器，终止时限放到 30 分钟；其余池 5 分钟
  local term=300s; [[ "$name" == gateway ]] && term=1800s
  cat > "$f" <<EOF
; php-fpm 池：jdy2-$name  （第二套实例 5174，$path）
; 由 /opt/jdy2/bin/04-fpm-nginx.sh 生成，别手改。
[jdy2-$name]
user = $RUN_USER
group = $RUN_GROUP
listen = /run/php-fpm/jdy2-$name.sock
listen.owner = $RUN_USER
listen.group = $RUN_GROUP
listen.mode = 0660
listen.backlog = 512
pm = dynamic
pm.max_children = $maxc
pm.start_servers = $start
pm.min_spare_servers = $minsp
pm.max_spare_servers = $maxsp
pm.max_requests = 500
request_terminate_timeout = $term
request_slowlog_timeout = 30s
slowlog = /var/log/php-fpm/jdy2-$name-slow.log
pm.status_path = /fpm-status
ping.path = /fpm-ping
catch_workers_output = yes
decorate_workers_output = no
clear_env = no
php_admin_value[error_log] = /var/log/php-fpm/jdy2-$name-error.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = $mem
php_admin_value[max_execution_time] = 0
php_admin_value[upload_max_filesize] = 50M
php_admin_value[post_max_size] = 50M
php_admin_value[opcache.validate_timestamps] = 1
php_admin_value[opcache.revalidate_freq] = 2
EOF
  echo "   $f"
}

render_site() {   # name port path ...
  local name="$1" port="$2" path="$3"
  local root="$JDY2_BE/$path"
  local rt=300s; [[ "$name" == gateway ]] && rt=1800s   # 同上：网关要撑住 AI SSE 长连接
  local f="/etc/nginx/conf.d/jdy2-$name.conf"; guard_path "$f"
  cat > "$f" <<EOF
# nginx 站点：jdy2-$name → php-fpm 池 jdy2-$name（第二套实例，仅本机可达）
# 由 /opt/jdy2/bin/04-fpm-nginx.sh 生成，别手改。
upstream jdy2_${name}_fpm {
    server unix:/run/php-fpm/jdy2-$name.sock;
    keepalive 8;
}
server {
    listen 127.0.0.1:$port;
    server_name _;
    root $root/public;
    index index.php;
    access_log /var/log/nginx/jdy2-$name.access.log main;
    error_log  /var/log/nginx/jdy2-$name.error.log warn;
    client_max_body_size 50m;
    gzip off;
    location = /fpm-status { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${name}_fpm; }
    location = /fpm-ping   { access_log off; allow 127.0.0.1; deny all; include fastcgi_params; fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name; fastcgi_pass jdy2_${name}_fpm; }
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
    location ~ \.php\$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT   \$realpath_root;
        fastcgi_pass jdy2_${name}_fpm;
        fastcgi_keep_conn on;
        fastcgi_index index.php;
        fastcgi_connect_timeout 10s;
        fastcgi_send_timeout    $rt;
        fastcgi_read_timeout    $rt;
        fastcgi_buffering off;
        # 请求体必须缓冲（nginx 默认）：关掉后 Transfer-Encoding: chunked 的 POST（Java HttpURLConnection，如 qrstudio 调
        # /external-auth/context）到 php-fpm 时没有 CONTENT_LENGTH，php://input 为空 → Laravel 校验 422。响应仍不缓冲（SSE）。
        fastcgi_request_buffering on;
        fastcgi_hide_header X-Powered-By;
    }
    location ~ /\.(?!well-known) { deny all; }
}
EOF
  echo "   $f"
}

# 可选端口覆盖（JDY2_WEBOFFICE_PORT / JDY2_BRIDGE_PORT …）来自 jdy2.conf；没有就用默认
[[ -f "$JDY2_CONF" ]] && source "$JDY2_CONF" || true

# 5174 入口与域名 HTTPS 入口共用同一组 location（只有 Host 头写法不同：5174 带端口，域名不带）
front_locations() {   # <host_expr> <inc>
  local H="$1" inc="$2"
  cat <<EOF
    location / {
        try_files \$uri \$uri/ /index.html;
    }
    location /assets/ {
        access_log off;
        expires 7d;
    }
    # AI 工作台：SSE 长连接（生成流水线最长 ~26 分钟），单独放宽读超时
    location ^~ /api/v1/ai-generator/ {
        proxy_pass http://127.0.0.1:$GW_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header Connection "";
        proxy_read_timeout 1800s;
        proxy_send_timeout 1800s;
        proxy_buffering off;
        proxy_request_buffering off;
        proxy_cache off;
    }
    # WPS WebOffice 集群回调 + 签名直链：/wps/ 直通 weboffice-service（去掉 /wps 前缀），不经网关。
    # 控制台「回调地址」填 http://<公网IP>:$FRONT_PORT/wps；签名 / token 都在 weboffice-service 里校验。
    location ^~ /wps/ {
        proxy_pass http://127.0.0.1:${JDY2_WEBOFFICE_PORT:-9214}/;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Prefix /wps;
        proxy_set_header Connection "";
        proxy_read_timeout 300s;
        proxy_send_timeout 300s;
        proxy_buffering off;
        proxy_request_buffering off;
    }
    # 身份桥（普惠智巡 ↔ 津点云，bridge-service）：/bridge-api/ 去前缀直通 127.0.0.1:${JDY2_BRIDGE_PORT:-9216}，不经网关。
    # 同源挂在 5174 下，落地页才能写 vueweb 的 localStorage；HMAC canonical 用公网路径（X-Forwarded-Prefix）。见 12-bridge-service.sh
    location ^~ /bridge-api/ {
        proxy_pass http://127.0.0.1:${JDY2_BRIDGE_PORT:-9216}/;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header X-Forwarded-Prefix /bridge-api;
        proxy_set_header Connection "";
        proxy_read_timeout 120s;
        proxy_send_timeout 120s;
        proxy_buffering off;
        proxy_request_buffering off;
        proxy_hide_header X-Powered-By;
    }
    # 问卷填写 H5（survey-service/h5 构建产物）：短链 http://<公网IP>:$FRONT_PORT/s/<code> 与编辑器预览 /s/preview。
    # 静态 SPA，history 路由回落到 /s/index.html；接口仍走同源 /api → 网关。见 11-survey-service.sh
    location ^~ /s/ {
        alias $JDY2_ROOT/survey-service/h5/dist/;
        index index.html;
        try_files \$uri \$uri/ /s/index.html;
    }
    # 消息中心 / 定时任务（Gitee crontab，PHP）：/crontab/ 去前缀直通 127.0.0.1:${JDY2_CRONTAB_PORT:-9217}。
    # PC（VITE_CRONTAB_API_BASE_URL）/ 小程序（CRONTAB_API_BASE_URL）调 <公网>/crontab/web/Api.xxx。见 14-crontab.sh
    location ^~ /crontab/ {
        proxy_pass http://127.0.0.1:${JDY2_CRONTAB_PORT:-9217}/;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header X-Forwarded-Prefix /crontab;
        proxy_set_header Connection "";
        proxy_read_timeout 300s;
        proxy_send_timeout 300s;
        proxy_buffering off;
        proxy_request_buffering off;
        proxy_hide_header X-Powered-By;
    }
    # 站内信 MQTT over WebSocket（jdy2-mosquitto 127.0.0.1:${JDY2_MQTT_WS_PORT:-9220}）：PC 用 VITE_MQTT_URL=wss://<域名>/mqtt 订阅 admin/push/<uid>
    # 路径用 /mqtt 与现网 crontab.jdyclouds.com 一致——百度云加速的「动态加速」按域名 + URI 放行 WebSocket，用户按现网配置填的是 /mqtt；
    # /crontab-mqtt 保留为别名（直连 5174 端口时两者都通）。
    location = /mqtt { rewrite ^ /crontab-mqtt last; }
    location = /crontab-mqtt {
        access_log /var/log/nginx/jdy2-ws.log jdy2_ws;
        proxy_pass http://127.0.0.1:${JDY2_MQTT_WS_PORT:-9220}/;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection \$jdy2_connection_upgrade;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_read_timeout 3600s;
        proxy_send_timeout 3600s;
        proxy_buffering off;
    }
    # 二维码服务（Gitee qrstudio，Spring Boot 127.0.0.1:${JDY2_QRSTUDIO_PORT:-9218}）：/qr/ 去前缀反代后端（含公开短链 /qr/q/<code> 与 /qr/api/v1/**），
    # /qrstudio/ 静态托管 iframe 前端（frontend/），PC「二维码管理」用 VITE_QRSTUDIO_IFRAME_URL 嵌入。见 16-qrstudio.sh
    location ^~ /qr/ {
        proxy_pass http://127.0.0.1:${JDY2_QRSTUDIO_PORT:-9218}/;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header X-Forwarded-Prefix /qr;
        proxy_set_header Connection "";
        proxy_read_timeout 120s;
        proxy_send_timeout 120s;
        proxy_buffering off;
        proxy_request_buffering off;
    }
    location ^~ /qrstudio/ {
        alias $JDY2_ROOT/qrstudio/frontend/;
        index index.html;
        try_files \$uri \$uri/ =404;
        location ~* \.(js|css|svg|png|woff2?)\$ { expires 1h; }
    }
    # 上传文件直出：oss-service（127.0.0.1:9209，local 盘 public/storage → storage/app/public）的 access_url 形如 <公网>/storage/<key>。
    # 先问 oss-service，404 再回落网关（网关自己 storage:link 下的旧文件 / 其它服务）。见 17-oss-service.sh
    location ^~ /storage/ {
        proxy_pass http://127.0.0.1:9209;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header Connection "";
        proxy_intercept_errors on;
        error_page 404 502 = @jdy2_gw_storage;
        expires 7d;
        add_header Cache-Control "public";
    }
    location @jdy2_gw_storage {
        proxy_pass http://127.0.0.1:$GW_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header Connection "";
    }
    location ~ ^/(api|storage|up|health|sanctum|broadcasting)(/|\$) {
        proxy_pass http://127.0.0.1:$GW_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host $H;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header X-Forwarded-Host $H;
        proxy_set_header Connection "";
        proxy_read_timeout 300s;
        proxy_send_timeout 300s;
        proxy_buffering off;
        proxy_request_buffering off;
    }
    # 写死系统（hardsys）：/hs/{slug}/** 入口，见 10-hardsys.sh
    include $inc;
EOF
}

# http 级 map（WebSocket 升级头），单独一个文件，front / domain 两个 server 共用；conf.d/*.conf 都在同一 http 块里
render_maps() {
  # 文件名带 00 让它在所有 jdy2-*.conf 之前加载（conf.d 按字母序 include；map 变量是惰性解析无所谓，log_format 必须先定义）
  local f="/etc/nginx/conf.d/jdy2-00-maps.conf"; guard_path "$f"
  rm -f /etc/nginx/conf.d/jdy2-maps.conf
  cat > "$f" <<'EOF'
# jdy2 公共 map / log_format（由 /opt/jdy2/bin/04-fpm-nginx.sh 生成，别手改；文件名 00 保证最先加载）
map $http_upgrade $jdy2_connection_upgrade {
    default upgrade;
    ''      close;
}
# WebSocket 入口专用日志（排查 CDN 有没有把 Upgrade / Connection 头带到源站）
log_format jdy2_ws '$time_local $remote_addr "$request" $status proto=$server_protocol upgrade="$http_upgrade" connection="$http_connection" ws-proto="$http_sec_websocket_protocol" via="$http_via" xff="$http_x_forwarded_for"';
EOF
  echo "   $f"
}

# 前面还有一层反向代理（三台机器的部署里，公网入口机把请求转给本机）时，nginx 看到的来源地址是那台入口机，
# 按地址限流（问卷公开填写、身份桥登录）和日志里的 IP 就都成了同一个。jdy2.conf 写 JDY2_TRUSTED_PROXY=<入口机内网 IP>
# （多个用逗号隔开，可以写网段）以后，这里生成一个 http 级的 realip 配置：只信这些地址带来的 X-Forwarded-For。
# 没写就不生成（老机器前面是 CDN，没配过，保持原样）。注意它对这台 nginx 上所有站点都生效。
render_realip() {
  local f="/etc/nginx/conf.d/jdy2-00-realip.conf"; guard_path "$f"
  if [[ -z "${JDY2_TRUSTED_PROXY:-}" ]]; then
    if [[ -f "$f" ]]; then rm -f "$f"; echo "   已删除 $f（jdy2.conf 没有 JDY2_TRUSTED_PROXY）"; fi
    return 0
  fi
  local ip
  for ip in ${JDY2_TRUSTED_PROXY//,/ }; do   # 先全部验一遍再动文件
    [[ "$ip" =~ ^[0-9a-fA-F.:]+(/[0-9]+)?$ ]] || die "JDY2_TRUSTED_PROXY 里的 $ip 不是 IP 或网段"
  done
  {
    echo "# 真实来源地址：只信入口机带来的 X-Forwarded-For。由 /opt/jdy2/bin/04-fpm-nginx.sh 按 jdy2.conf 的 JDY2_TRUSTED_PROXY 生成，别手改。"
    for ip in ${JDY2_TRUSTED_PROXY//,/ }; do echo "set_real_ip_from $ip;"; done
    echo "real_ip_header X-Forwarded-For;"
    echo "real_ip_recursive on;"
  } > "$f"
  echo "   $f"
}

hs_inc() {
  # 写死系统 /hs/ 入口由 10-hardsys.sh 写进 jdy2-hs-front.inc（.inc 不会被 conf.d/*.conf 自动加载，只在这里 include）；
  # 还没跑 10 时先放一个空占位，免得 include 找不到文件
  local inc="/etc/nginx/conf.d/jdy2-hs-front.inc"; guard_path "$inc"
  [[ -f "$inc" ]] || printf '# 占位：写死系统 /hs/ 入口由 /opt/jdy2/bin/10-hardsys.sh 生成\n' > "$inc"
  echo "$inc"
}

render_front() {
  local f="/etc/nginx/conf.d/jdy2-front.conf"; guard_path "$f"
  local inc; inc=$(hs_inc)
  {
    cat <<EOF
# 第二套实例前端（Gitee 上游 vueweb master）：$FRONT_PORT 对外；/api /storage /up /health 同源反代到网关 127.0.0.1:$GW_PORT
# 由 /opt/jdy2/bin/04-fpm-nginx.sh 生成，别手改。
server {
    listen $FRONT_PORT default_server;
    listen [::]:$FRONT_PORT default_server;
    server_name _;
    root $JDY2_FE/dist;
    index index.html;
    access_log /var/log/nginx/jdy2-front.access.log main;
    error_log  /var/log/nginx/jdy2-front.error.log warn;
    client_max_body_size 50m;

EOF
    front_locations '$host:$server_port' "$inc"
    echo "}"
  } > "$f"
  echo "   $f"
}

# 域名 HTTPS 入口（13-domain.sh 写 jdy2.conf：JDY2_DOMAIN / JDY2_SSL_CERT / JDY2_SSL_KEY）：443 ssl 同一组 location，80 只做 301。
# 只新增 server 块（按 server_name 命中），不改 nginx.conf 默认 80 站点，也不碰任何 jdy-*。
render_domain() {
  local f="/etc/nginx/conf.d/jdy2-domain.conf"; guard_path "$f"
  if [[ -z "${JDY2_DOMAIN:-}" || -z "${JDY2_SSL_CERT:-}" || -z "${JDY2_SSL_KEY:-}" ]]; then
    [[ -f "$f" ]] && { warn "jdy2.conf 没有 JDY2_DOMAIN / JDY2_SSL_*，删除旧的 $f"; rm -f "$f"; }
    return 0
  fi
  [[ -r "$JDY2_SSL_CERT" && -r "$JDY2_SSL_KEY" ]] || die "证书文件不存在：$JDY2_SSL_CERT / $JDY2_SSL_KEY"
  local inc; inc=$(hs_inc)
  {
    cat <<EOF
# 第二套实例域名入口：https://$JDY2_DOMAIN（443，与 $FRONT_PORT 完全同一组 location）；80 仅 301 到 https。
# 由 /opt/jdy2/bin/04-fpm-nginx.sh 生成（配置来自 /opt/jdy2/jdy2.conf 的 JDY2_DOMAIN / JDY2_SSL_CERT / JDY2_SSL_KEY），别手改。
server {
    listen 80;
    listen [::]:80;
    server_name $JDY2_DOMAIN;
    access_log /var/log/nginx/jdy2-domain.access.log main;
    location / { return 301 https://\$host\$request_uri; }
}
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name $JDY2_DOMAIN;
    ssl_certificate     $JDY2_SSL_CERT;
    ssl_certificate_key $JDY2_SSL_KEY;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers off;
    ssl_session_cache shared:jdy2_ssl:10m;
    ssl_session_timeout 1d;
    ssl_session_tickets off;
    add_header Strict-Transport-Security "max-age=15552000" always;
    root $JDY2_FE/dist;
    index index.html;
    access_log /var/log/nginx/jdy2-domain.access.log main;
    error_log  /var/log/nginx/jdy2-domain.error.log warn;
    client_max_body_size 50m;

EOF
    front_locations '$host' "$inc"
    echo "}"
  } > "$f"
  echo "   $f"
}

log "1) php-fpm 池"
install -d -m 755 /var/log/php-fpm /run/php-fpm
each_app render_pool
php-fpm -t >/dev/null 2>&1 || { php-fpm -t; die "php-fpm 配置校验失败，未 reload"; }
systemctl reload php-fpm
wait_sock() { local s="/run/php-fpm/jdy2-$1.sock" i; for i in $(seq 1 60); do [[ -S "$s" ]] && return 0; sleep 0.5; done; die "池 jdy2-$1 socket 没起来"; }
each_app wait_sock
echo "   sockets: $(ls /run/php-fpm/ | grep jdy2 | tr '\n' ' ')"

log "2) nginx 站点"
each_app render_site
render_maps
render_realip
render_front
render_domain
mkdir -p "$JDY2_FE/dist"; [[ -f "$JDY2_FE/dist/index.html" ]] || echo '<!doctype html><title>jdy2</title><p>jdy2 frontend building...</p>' > "$JDY2_FE/dist/index.html"
nginx -t >/dev/null 2>&1 || { nginx -t; die "nginx 配置校验失败，未 reload"; }
systemctl reload nginx
sleep 1

log "3) 健康"
h() { printf '   %-12s :%-5s /up=%s /health=%s fpm-ping=%s\n' "$1" "$2" "$(http_code "http://127.0.0.1:$2/up")" "$(http_code "http://127.0.0.1:$2/health")" "$(curl -s -m 5 "http://127.0.0.1:$2/fpm-ping" || echo none)"; }
each_app h
printf '   %-12s :%-5s index=%s  /up(via proxy)=%s\n' front "$FRONT_PORT" "$(http_code "http://127.0.0.1:$FRONT_PORT/")" "$(http_code "http://127.0.0.1:$FRONT_PORT/up")"
if [[ -n "${JDY2_DOMAIN:-}" && -f /etc/nginx/conf.d/jdy2-domain.conf ]]; then
  printf '   %-12s https://%s  index=%s  /up=%s  http→301=%s\n' domain "$JDY2_DOMAIN" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$JDY2_DOMAIN:443:127.0.0.1" "https://$JDY2_DOMAIN/" || true)" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$JDY2_DOMAIN:443:127.0.0.1" "https://$JDY2_DOMAIN/up" || true)" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$JDY2_DOMAIN:80:127.0.0.1" "http://$JDY2_DOMAIN/" || true)"
fi

log "4) 现网回归（只读）"
printf '   gateway 8080 /up=%s   front 5173 =%s   forms 9102 /health=%s   company 9107 /health=%s   ai 9113 /up=%s\n' \
  "$(http_code http://127.0.0.1:8080/up)" "$(http_code http://127.0.0.1:5173/)" "$(http_code http://127.0.0.1:9102/health)" "$(http_code http://127.0.0.1:9107/health)" "$(http_code http://127.0.0.1:9113/up)"
printf '   workers: ai=%s gateway=%s   php-fpm=%s nginx=%s\n' "$(systemctl is-active jdy-ai-worker)" "$(systemctl is-active jdy-gateway-worker)" "$(systemctl is-active php-fpm)" "$(systemctl is-active nginx)"
log "完成"
