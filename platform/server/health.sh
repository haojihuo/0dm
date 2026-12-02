#!/usr/bin/env bash
# 健康快照：jdy2 各端口 + 现网只读回归
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
chmod 755 "$JDY2_ROOT" 2>/dev/null || true
h() { printf '   %-12s :%-5s /up=%s /health=%s fpm-ping=%s\n' "$1" "$2" "$(http_code "http://127.0.0.1:$2/up")" "$(http_code "http://127.0.0.1:$2/health")" "$(curl -s -m 5 "http://127.0.0.1:$2/fpm-ping" | head -c 12 | tr -d '\n' || echo none)"; }
echo "jdy2:"; each_app h
if [[ -f "$JDY2_ROOT/ai-service/artisan" ]]; then
  AI_PORT=$(grep -E '^JDY2_AI_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); AI_PORT=${AI_PORT:-9213}
  h ai "$AI_PORT"
  printf '   %-12s gateway→ai meta=%s   worker 进程=%s   队列积压=%s\n' "ai-bridge" "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/ai-generator/meta")" \
    "$(pgrep -f "$JDY2_ROOT/ai-service/artisan queue:work" | wc -l)" "$(mysql_jdy2 -N -e "SELECT COUNT(*) FROM ${DB_PREFIX}newcube_ai.jobs" 2>/dev/null || echo '?')"
fi
if [[ -f "$JDY2_ROOT/survey-service/artisan" ]]; then
  SV_PORT=$(grep -E '^JDY2_SURVEY_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); SV_PORT=${SV_PORT:-9215}
  h survey "$SV_PORT"
  printf '   %-12s gateway /survey/me=%s(401 即正常)  公开 /survey-public/x=%s(404 即正常)  H5 /s/=%s\n' "survey-bridge" \
    "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/survey/me")" "$(http_code "http://127.0.0.1:$GW_PORT/api/v1/survey-public/zzzz")" "$(http_code "http://127.0.0.1:$FRONT_PORT/s/")"
fi
if [[ -f "$JDY2_ROOT/bridge-service/artisan" ]]; then
  BR_PORT=$(grep -E '^JDY2_BRIDGE_PORT=' "$JDY2_CONF" 2>/dev/null | cut -d= -f2); BR_PORT=${BR_PORT:-9216}
  h bridge "$BR_PORT"
  printf '   %-12s 5174 /bridge-api/health=%s  无签名 ping=%s(401 即正常；503=对接密钥未填)  无票 landing=%s(400 即正常)  配置=%s\n' "bridge-api" \
    "$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/health")" "$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/bridge/v1/ping")" \
    "$(http_code "http://127.0.0.1:$FRONT_PORT/bridge-api/sso/landing")" "$(curl -s -m 5 "http://127.0.0.1:$BR_PORT/health" | tr -d '\n' | sed -E 's/.*"configured":(\{[^}]*\}).*/configured=\1/')"
fi
printf '   %-12s :%-5s index=%s  /up(via proxy)=%s\n' front "$FRONT_PORT" "$(http_code "http://127.0.0.1:$FRONT_PORT/")" "$(http_code "http://127.0.0.1:$FRONT_PORT/up")"
if [[ -n "$PUBLIC_DOMAIN" && -f /etc/nginx/conf.d/jdy2-domain.conf ]]; then
  hd() { curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$PUBLIC_DOMAIN:443:127.0.0.1" "https://$PUBLIC_DOMAIN$1" || true; }
  printf '   %-12s https://%s  index=%s  /up=%s  /bridge-api/health=%s  http→%s  证书到期=%s\n' domain "$PUBLIC_DOMAIN" "$(hd /)" "$(hd /up)" "$(hd /bridge-api/health)" \
    "$(curl -s -o /dev/null -m 10 -w '%{http_code}' --resolve "$PUBLIC_DOMAIN:80:127.0.0.1" "http://$PUBLIC_DOMAIN/" || true)" \
    "$(echo | openssl s_client -connect 127.0.0.1:443 -servername "$PUBLIC_DOMAIN" 2>/dev/null | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)"
fi
if [[ -d /opt/jdy ]]; then
  # 只有老机器上有另一套（现网 5173）：顺手看一眼它没受影响。新机器上没有 /opt/jdy，不显示这一段。
  echo "现网（只读）:"
  printf '   gateway 8080 /up=%s   front 5173=%s   forms 9102=%s   company 9107=%s   users 9106=%s   ai 9113=%s\n' \
    "$(http_code http://127.0.0.1:8080/up)" "$(http_code http://127.0.0.1:5173/)" "$(http_code http://127.0.0.1:9102/health)" "$(http_code http://127.0.0.1:9107/health)" "$(http_code http://127.0.0.1:9106/health)" "$(http_code http://127.0.0.1:9113/up)"
  printf '   jdy-ai-worker=%s jdy-gateway-worker=%s php-fpm=%s nginx=%s\n' "$(systemctl is-active jdy-ai-worker)" "$(systemctl is-active jdy-gateway-worker)" "$(systemctl is-active php-fpm)" "$(systemctl is-active nginx)"
else
  printf '   php-fpm=%s nginx=%s mysqld=%s mongod=%s crond=%s\n' "$(systemctl is-active php-fpm)" "$(systemctl is-active nginx)" "$(systemctl is-active mysqld)" "$(systemctl is-active mongod)" "$(systemctl is-active crond)"
fi
if [[ "${1:-}" == "-v" ]]; then
  echo "--- gateway 8081 /up 响应头:"; curl -s -I -m 10 http://127.0.0.1:8081/up | head -5
  echo "--- nginx jdy2-gateway error log 尾:"; tail -5 /var/log/nginx/jdy2-gateway.error.log 2>/dev/null
  echo "--- laravel gateway log 尾:"; ls -t "$JDY2_BE"/backend/storage/logs/*.log 2>/dev/null | head -1 | xargs -r tail -5
fi
