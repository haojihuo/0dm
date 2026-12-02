#!/usr/bin/env bash
# 07：定时任务。幂等。
#   测试环境（JDY2_ENV=test，老机器）：每天 0:00（北京时间）自动跟上游更新 + 把测试账号写进 jdy2.conf 供 update.sh 做登录探测。
#   正式环境（JDY2_ENV=production）：不写测试账号；装每晚备份（backup.sh --install）；
#     自动跟上游更新默认不装（上游 master 一有提交当晚就上线，正式环境不合适），要装在 jdy2.conf 写 JDY2_AUTO_UPDATE=1 再跑本脚本；
#     不装时由人在合适的时候手工跑 /opt/jdy2/bin/update.sh。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
load_conf
[[ "$(id -u)" == 0 ]] || die "要 root"

AUTO=1
if [[ "$JDY2_ENV" == production ]]; then
  AUTO=0; [[ "${JDY2_AUTO_UPDATE:-0}" == 1 ]] && AUTO=1
  log "1) 正式环境：不写测试账号（update.sh 没有 JDY2_DEMO_MOBILE 时跳过登录探测，其余健康检查照做）"
else
  log "1) 测试账号探测信息 → $JDY2_CONF"
  grep -q '^JDY2_DEMO_MOBILE=' "$JDY2_CONF" || cat >> "$JDY2_CONF" <<EOF
JDY2_DEMO_MOBILE=13900001111
JDY2_DEMO_PASS=demo123456
JDY2_DEMO_COMPANY=2
EOF
fi
chmod 600 "$JDY2_CONF"

f=/etc/cron.d/jdy2-update; guard_path "$f"
if (( AUTO )); then
  log "2) $f"
  cat > "$f" <<'EOF'
# jdy2 每日自动从 Gitee 拉取并更新。显式用北京时间（服务器系统时区不一定是）。
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
0 0 * * * root /opt/jdy2/bin/update.sh >> /var/log/jdy2-update.log 2>&1
EOF
  chmod 644 "$f"
  touch /var/log/jdy2-update.log
  grep -v '^#' "$f"
else
  log "2) 不装自动更新（jdy2.conf 没有 JDY2_AUTO_UPDATE=1）"
  [[ -f "$f" ]] && { rm -f "$f"; log "   已删掉原有的 $f"; }
fi

chmod +x "$JDY2_BIN"/*.sh
systemctl is-active crond >/dev/null || { warn "crond 未运行，拉起"; systemctl enable --now crond; }
printf '   crond=%s   系统时区=%s   现在北京时间=%s\n' "$(systemctl is-active crond)" "$(timedatectl show -p Timezone --value 2>/dev/null)" "$(TZ=Asia/Shanghai date '+%F %T')"

if [[ "$JDY2_ENV" == production ]]; then
  log "3) 每晚备份"
  bash "$JDY2_BIN/backup.sh" --install
fi
log "完成"
