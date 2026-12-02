#!/usr/bin/env bash
# 05：前端 —— .env.local（gitignore 的 *.local）、pnpm install、vite build 到 dist.new 后原子切换为 dist。幂等。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
cd "$JDY2_FE"
guard_path "$JDY2_FE"
export HOME=/root CI=1

log "1) .env.local"
load_conf
cat > .env.local <<EOF
# jdy2（5174 第二套实例）本机覆盖：API 走同源反代，由 nginx jdy2-front.conf 转给网关 127.0.0.1:$GW_PORT
VITE_API_BASE_URL=$PUBLIC_BASE
VITE_AI_API_BASE_URL=$PUBLIC_BASE
EOF
# 消息中心 / MQTT / 二维码：仓库 .env 默认指向现网（crontab.jdyclouds.com / qrcode.jdyclouds.com），现网 crontab 只认 mp.jdyclouds.com 的 token，
# 5174 必须指向本机的 jdy2-crontab（14）/ jdy2-mosquitto / jdy2-qrstudio（16）。没跑 14 / 16 时保持仓库默认（不写键）。
if [[ -n "${JDY2_MQTT_PASS:-}" && -f /etc/nginx/conf.d/jdy2-crontab.conf ]]; then
  cat >> .env.local <<EOF
VITE_CRONTAB_API_BASE_URL=$PUBLIC_BASE/crontab/web
VITE_MQTT_ENABLED=true
VITE_MQTT_URL=${PUBLIC_BASE/http/ws}/crontab-mqtt
VITE_MQTT_USERNAME=${JDY2_MQTT_USER:-jdy2mq}
VITE_MQTT_PASSWORD=$JDY2_MQTT_PASS
EOF
else
  warn "没有 jdy2-crontab（先跑 14-crontab.sh），消息中心仍指向仓库默认（现网地址，在 5174 上会 401）"
fi
if [[ -f /etc/systemd/system/jdy2-qrstudio.service ]]; then
  cat >> .env.local <<EOF
VITE_QRSTUDIO_IFRAME_URL=$PUBLIC_BASE/qrstudio/
VITE_QRSTUDIO_API_BASE_URL=$PUBLIC_BASE/qr
EOF
else
  warn "没有 jdy2-qrstudio（先跑 16-qrstudio.sh），二维码仍指向仓库默认（现网地址）"
fi
grep -v '^#' .env.local | sed -E 's/^(VITE_MQTT_PASSWORD=).*/\1***/'

log "2) pnpm install（lock 不变时很快）"
# overlay 往 package.json 加了几个依赖，和上游的锁文件对不上，所以和 update.sh 一样不能 --frozen-lockfile
pnpm install --no-frozen-lockfile --prefer-offline 2>&1 | tail -3

log "3) vite build → dist.new"
rm -rf dist.new
# 不跑 package.json 的 postbuild（只是打印横幅）；typecheck 由上游 CI 负责，这里只出产物
VITE_BUILD_OUT_DIR=dist.new pnpm exec vite build 2>&1 | grep -vE '^\s*$|transforming|rendering chunks|computing gzip' | tail -8
[[ -f dist.new/index.html ]] || die "build 没有产出 dist.new/index.html"
echo "   dist.new: $(find dist.new -type f | wc -l) 个文件, $(du -sh dist.new | cut -f1)"
echo "   API 基址: $(grep -hoE "https?://($PUBLIC_HOST|${PUBLIC_DOMAIN:-__none__})(:[0-9]+)?" dist.new/assets/*.js | sort | uniq -c | tr '\n' ' ')"

log "4) 原子切换"
rm -rf dist.prev
[[ -d dist ]] && mv dist dist.prev
mv dist.new dist
chmod -R a+rX dist
printf '   5174 index=%s\n' "$(http_code "http://127.0.0.1:$FRONT_PORT/")"
log "完成 $(date '+%F %T')"
echo JDY2_05_DONE
