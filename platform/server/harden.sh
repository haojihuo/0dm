#!/usr/bin/env bash
# harden：jdy2 范围内的密钥文件权限收紧（幂等，可反复跑；14-crontab.sh 末尾也会调）。只碰 /opt/jdy2/**。
#   · 网关 + 7 个微服务的 .env 原来是 644 root:root —— 机器上任何用户（jdy2cron / jdy2-qr / mosquitto …）都能读到
#     DB 密码、AI_INTERNAL_TOKEN、MP_APPSECRET。改 640 root:nginx（php-fpm 以 nginx 跑，读得到；其它用户读不到）。
#   · Laravel storage/ 与 bootstrap/cache 去掉 other 位（里面有 cache：openid / 微信 access_token / 会话）。
#   · 其它独立服务的 .env / conf 校验仍是 640 且属组正确。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"

fix() {   # fix <mode> <owner:group> <file...>
  local mode="$1" og="$2"; shift 2
  local f
  for f in "$@"; do
    [[ -e "$f" ]] || continue
    guard_path "$f"
    chown "$og" "$f"; chmod "$mode" "$f"
  done
}

n=0
for f in "$JDY2_BE/backend/.env" "$JDY2_BE"/services/*/.env; do
  [[ -f "$f" ]] || continue
  fix 640 "root:$RUN_GROUP" "$f"; n=$((n+1))
done
log ".env：$n 个 Laravel 服务 → 640 root:$RUN_GROUP"

for d in "$JDY2_BE/backend/storage" "$JDY2_BE/backend/bootstrap/cache" "$JDY2_BE"/services/*/storage "$JDY2_BE"/services/*/bootstrap/cache; do
  [[ -d "$d" ]] || continue
  guard_path "$d"
  # 里面既有 php-fpm（nginx）写的文件，也有 root 跑 artisan config:cache / route:cache 写的 root:root 644 文件；
  # 去 other 位之前必须先把属组统一成 nginx 且组可读写，目录加 setgid 让以后 root 新建的文件也落在 nginx 组。
  chgrp -R "$RUN_GROUP" "$d" 2>/dev/null || true
  chmod -R g+rwX,o-rwx "$d" 2>/dev/null || true
  find "$d" -type d -exec chmod g+s {} + 2>/dev/null || true
done
log "storage / bootstrap/cache：属组 $RUN_GROUP、g+rwX、目录 setgid、去掉 other 位"

fix 640 "root:$RUN_GROUP" "$JDY2_ROOT/ai-service/.env" "$JDY2_ROOT/survey-service/.env" "$JDY2_ROOT/bridge-service/.env" \
  "$JDY2_ROOT/crontab/configs/db.php" "$JDY2_ROOT/crontab/mqtt/config.php"
[[ -f "$JDY2_ROOT/qrstudio/conf/qrstudio.env" ]] && fix 640 "root:jdy2-qr" "$JDY2_ROOT/qrstudio/conf/qrstudio.env" "$JDY2_ROOT/qrstudio/conf/application-local.yml"
fix 600 root:root "$JDY2_CONF" "$JDY2_GIT_CRED" "$JDY2_FE/.env.local"   # .env.local 含 VITE_MQTT_PASSWORD，构建以 root 跑，600 即可
[[ -d "$JDY2_ROOT/ssl" ]] && chmod 700 "$JDY2_ROOT/ssl"

# 复查：/opt/jdy2 下还有没有 other 可读的 .env / 含 PASS|SECRET|TOKEN 的配置
loose=$(find "$JDY2_ROOT" -maxdepth 4 \( -name '.env' -o -name '*.env' -o -name 'db.php' -o -name 'jdy2.conf' \) -perm /o+r \
  -not -path '*/node_modules/*' -not -path '*/.git/*' -not -path '*/vendor/*' -not -name '.env.example' -not -name '*.example' \
  -not -path "$JDY2_FE/.env" 2>/dev/null || true)   # vueweb/.env 是上游提交的公开构建配置，没有密钥
if [[ -n "$loose" ]]; then warn "仍对 other 可读（看一眼）："; echo "$loose" | sed 's/^/   /'; else log "复查：没有 other 可读的密钥文件"; fi
log "php-fpm 仍能读网关 .env：$(sudo -u "$RUN_USER" test -r "$JDY2_BE/backend/.env" && echo yes || echo NO!)   jdy2cron 读不到：$(id jdy2cron >/dev/null 2>&1 && { sudo -u jdy2cron test -r "$JDY2_BE/backend/.env" && echo 'CAN READ!' || echo ok; } || echo n/a)"
echo JDY2_HARDEN_DONE
