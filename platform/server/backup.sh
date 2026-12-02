#!/usr/bin/env bash
# 每晚备份（正式环境用；和 update.sh 更新前的那份库备份互不相干）：
#   ① 全部 jdy2_* MySQL 库  ② MongoDB 的 jdy2_* 库  ③ 配置和密钥（jdy2.conf、各服务 .env——里面有 APP_KEY，丢了已加密的数据解不开）
#   → 本机 /opt/jdy2/backup-daily/<时间>/（默认留 7 天，JDY2_BACKUP_KEEP_DAYS 可调）；
#   jdy2.conf 里填了 JDY2_BACKUP_TARGET（形如 root@10.0.0.3:/data/jdy2-backup，本机 root 到对方要能免密 ssh）时，
#   再把这一份 rsync 到 <目标>/daily/，并把上传的文件增量同步到 <目标>/files/（对方要先建好 daily 和 files 两个目录）。
#   对方那边保留多少天由对方自己清，本脚本不删远端的东西。
# 用法：backup.sh            跑一遍
#       backup.sh --install  装定时任务（北京时间每天 2:30，日志 /var/log/jdy2-backup.log）
# 只读库、只写 /opt/jdy2/backup-daily 和 /etc/cron.d/jdy2-backup。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

if [[ "${1:-}" == "--install" ]]; then
  f=/etc/cron.d/jdy2-backup; guard_path "$f"
  cat > "$f" <<'EOF'
# jdy2 每晚备份（北京时间 2:30），见 /opt/jdy2/bin/backup.sh
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Shanghai
30 2 * * * root /opt/jdy2/bin/backup.sh >> /var/log/jdy2-backup.log 2>&1
EOF
  chmod 644 "$f"; touch /var/log/jdy2-backup.log
  log "已装 $f（目标：${JDY2_BACKUP_TARGET:-只留本机，没填 JDY2_BACKUP_TARGET}）"
  exit 0
fi

say() { printf '[%s] %s\n' "$(date '+%F %T')" "$*"; }
exec 8>/run/jdy2-backup.lock
flock -n 8 || { say "上一轮备份还在跑，跳过"; exit 0; }

BK_ROOT=$JDY2_ROOT/backup-daily
KEEP=${JDY2_BACKUP_KEEP_DAYS:-7}
BK="$BK_ROOT/$(date +%Y%m%d-%H%M%S)"
guard_path "$BK"
mkdir -p "$BK"; chmod 700 "$BK_ROOT" "$BK"
FAIL=0
say "========== jdy2 backup start → $BK"

# ---- 1. MySQL ---------------------------------------------------------------
DBS=$(mysql_root -N -e "SHOW DATABASES LIKE 'jdy2\\_%'" || true)
[[ -n "$DBS" ]] || { say "没列出任何 jdy2_* 库（MySQL root 连不上？），停"; exit 1; }
for db in $DBS; do
  guard_db "$db"
  if ! mysqldump_root --single-transaction --skip-lock-tables --no-tablespaces --routines=false --events=false "$db" 2>/dev/null | gzip > "$BK/$db.sql.gz"; then
    say "MySQL 备份失败：$db"; FAIL=1
  fi
done
say "MySQL：$(echo "$DBS" | wc -w) 个库"

# ---- 2. MongoDB（打印模板正文、数据工厂）--------------------------------------
if command -v mongodump >/dev/null 2>&1 && command -v mongosh >/dev/null 2>&1; then
  MDBS=$(mongosh --quiet --host 127.0.0.1 --port 27017 --eval 'print(db.adminCommand({listDatabases:1}).databases.map(d=>d.name).filter(n=>/^jdy2_/.test(n)).join(" "))' 2>/dev/null || true)
  for db in $MDBS; do
    guard_db "$db"
    mongodump --quiet --host 127.0.0.1 --port 27017 --db "$db" --gzip --archive="$BK/mongo-$db.archive.gz" || { say "MongoDB 备份失败：$db"; FAIL=1; }
  done
  say "MongoDB：$(echo "$MDBS" | wc -w) 个库"
else
  say "没有 mongodump / mongosh（包 mongodb-database-tools、mongodb-mongosh），MongoDB 没备份"; FAIL=1
fi

# ---- 3. 配置和密钥 ------------------------------------------------------------
conf=()
for p in "$JDY2_CONF" "$JDY2_MYSQL_ROOT_CNF" "$JDY2_BE/backend/.env" "$JDY2_BE"/services/*/.env \
         "$JDY2_ROOT"/{ai-service,survey-service,bridge-service,weboffice-service}/.env \
         "$JDY2_ROOT/crontab/configs/db.php" "$JDY2_ROOT/crontab/mqtt/config.php" \
         "$JDY2_ROOT/qrstudio/conf" "$JDY2_ROOT/mosquitto/mosquitto.conf" "$JDY2_ROOT/mosquitto/passwd" "$JDY2_FE/.env.local"; do
  [[ -e "$p" ]] && conf+=("${p#/}")
done
if (( ${#conf[@]} )); then
  (umask 077; tar -czf "$BK/conf.tar.gz" -C / "${conf[@]}") || { say "配置打包失败"; FAIL=1; }
fi
say "本机这一份：$(du -sh "$BK" | cut -f1)"

# ---- 4. 本机只留 KEEP 天 ------------------------------------------------------
find "$BK_ROOT" -mindepth 1 -maxdepth 1 -type d -mtime +"$KEEP" -exec rm -rf {} + 2>/dev/null || true

# ---- 5. 送到备份机 ------------------------------------------------------------
T=${JDY2_BACKUP_TARGET:-}
if [[ -n "$T" ]]; then
  RS=(rsync -a -e "ssh -o BatchMode=yes -o ConnectTimeout=20")
  "${RS[@]}" "$BK" "${T%/}/daily/" || { say "送备份到 $T 失败"; FAIL=1; }
  # 上传的文件：不进按日期的目录，单独一份增量同步（不带 --delete，这边误删了那边还在）
  for pair in "oss:$JDY2_BE/services/oss-service/storage/app" "gateway:$JDY2_BE/backend/storage/app" \
              "survey:$JDY2_ROOT/survey-service/storage/app" "weboffice:$JDY2_ROOT/weboffice-service/storage/app"; do
    name=${pair%%:*}; dir=${pair#*:}
    [[ -d "$dir" ]] || continue
    "${RS[@]}" "$dir/" "${T%/}/files/$name/" || { say "同步上传文件失败：$name"; FAIL=1; }
  done
  say "已送到 $T"
else
  say "jdy2.conf 没填 JDY2_BACKUP_TARGET：只留在本机（上传的文件没有另存）"
fi

if (( FAIL )); then say "========== jdy2 backup FAILED（上面有失败项）"; exit 1; fi
say "========== jdy2 backup OK"
