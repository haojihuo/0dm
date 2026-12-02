#!/usr/bin/env bash
# 01：服务器准备 —— 装 git、建目录、生成 jdy2 库密码、建 MySQL 用户与 8 个库。幂等，可重复跑。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

log "1) git"
if ! command -v git >/dev/null 2>&1; then
  dnf -y -q install git >/dev/null
fi
git --version

log "2) 目录"
mkdir -p "$JDY2_BIN" "$JDY2_LOG" "$JDY2_BAK"
chmod 755 "$JDY2_ROOT"   # nginx 要进来读 vueweb/dist；里面的密钥文件（jdy2.conf / .gitee-credentials / ssl）各自是 600 / 700

log "3) 库密码"
# jdy2.conf 可以事先建好（新机器要先写 JDY2_PUBLIC_HOST / JDY2_ENV），这里只在缺 JDY2_DB_PASS 时补一行
if ! grep -qE '^JDY2_DB_PASS=.+' "$JDY2_CONF" 2>/dev/null; then
  umask 077
  printf 'JDY2_DB_PASS=%s\n' "$(openssl rand -hex 12)" >> "$JDY2_CONF"
  umask 022
  log "   已生成库密码，写入 $JDY2_CONF"
else
  log "   $JDY2_CONF 里已有库密码，沿用"
fi
chmod 600 "$JDY2_CONF"
load_conf
log "   本机地址 PUBLIC_HOST=$PUBLIC_HOST   运行环境 JDY2_ENV=$JDY2_ENV"
# mysql_root 把报错丢掉了，root 连不上时后面会不出声地停下，先在这里说清楚
mysql_root -e 'SELECT 1' >/dev/null || die "MySQL root 连不上：把 root 口令写进 $JDY2_MYSQL_ROOT_CNF（600；三行：[client] / user=root / password=口令），没有这个文件时按 root/root 连"

log "4) MySQL 用户 $DB_USER（仅 ${DB_PREFIX}% 权限）"
mysql_root <<SQL
CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost'  IDENTIFIED BY '$JDY2_DB_PASS';
ALTER USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$JDY2_DB_PASS';
ALTER USER '$DB_USER'@'localhost'  IDENTIFIED BY '$JDY2_DB_PASS';
GRANT ALL PRIVILEGES ON \`jdy2\\_%\`.* TO '$DB_USER'@'127.0.0.1';
GRANT ALL PRIVILEGES ON \`jdy2\\_%\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL

log "5) 平台库"
create_db() { local db="${DB_PREFIX}$4"; guard_db "$db"; mysql_root -e "CREATE DATABASE IF NOT EXISTS \`$db\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"; echo "   $db"; }
each_app create_db

log "6) 用 jdy2 账号自检权限"
mysql_jdy2 -N -e "SHOW DATABASES LIKE 'jdy2\\_%'"
if mysql_jdy2 -N -e "SELECT 1 FROM newcube.migrations LIMIT 1" >/dev/null 2>&1; then
  die "jdy2 账号竟然能读现网 newcube 库，权限不对，停"
else
  log "   jdy2 读不到现网 newcube 库 ✔（预期）"
fi

log "7) Gitee 凭据"
if [[ -f "$JDY2_GIT_CRED" ]]; then chmod 600 "$JDY2_GIT_CRED"; log "   $JDY2_GIT_CRED 就绪"; else warn "   还没上传 $JDY2_GIT_CRED，02-clone 之前要先推上来"; fi

log "完成"
