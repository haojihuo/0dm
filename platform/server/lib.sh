#!/usr/bin/env bash
# jdy2（5174 第二套实例）公共常量与函数。所有 jdy2 脚本 source 本文件。
# 红线：只允许触碰 jdy2* 命名资源；任何路径/库名/端口若落到现网（/opt/jdy、jdy-*、newcube*、company_*、5173/8080/91xx）立即退出。
set -euo pipefail

JDY2_ROOT=/opt/jdy2
JDY2_BE=$JDY2_ROOT/newcube
JDY2_FE=$JDY2_ROOT/vueweb
JDY2_BIN=$JDY2_ROOT/bin
JDY2_LOG=$JDY2_ROOT/logs
JDY2_BAK=$JDY2_ROOT/backup
JDY2_CONF=$JDY2_ROOT/jdy2.conf          # 含 JDY2_DB_PASS
JDY2_GIT_CRED=$JDY2_ROOT/.gitee-credentials

# 这台机器自己的地址（不带域名时的入口 http://<地址>:5174）。默认是老机器；新机器在 jdy2.conf 写 JDY2_PUBLIC_HOST=<本机 IP>，不用改这里。
PUBLIC_HOST=114.66.45.215
FRONT_PORT=5174
GW_PORT=8081
# 运行环境：test（默认，老机器 5174 的测试口径：调试模式、固定验证码、测试账号）/ production（jdy2.conf 写 JDY2_ENV=production）。
JDY2_ENV=test
if [[ -f "$JDY2_CONF" ]]; then
  _ph=$(grep -E '^JDY2_PUBLIC_HOST=' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  [[ -n "${_ph:-}" ]] && PUBLIC_HOST="$_ph"
  _pe=$(grep -E '^JDY2_ENV=' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  [[ -n "${_pe:-}" ]] && JDY2_ENV="$_pe"
  unset _ph _pe
fi
case "$JDY2_ENV" in test|production) ;; *) printf '[jdy2] jdy2.conf 的 JDY2_ENV 只能是 test 或 production（现在是 %s）\n' "$JDY2_ENV" >&2; exit 1 ;; esac
PUBLIC_BASE="http://$PUBLIC_HOST:$FRONT_PORT"
# 域名 + HTTPS（13-domain.sh）：jdy2.conf 里有 JDY2_PUBLIC_BASE 时所有脚本写出去的公网地址都用它（IP:5174 入口仍保留）
PUBLIC_DOMAIN=""
if [[ -f "$JDY2_CONF" ]]; then
  _pb=$(grep -E '^JDY2_PUBLIC_BASE=' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  [[ -n "${_pb:-}" ]] && PUBLIC_BASE="${_pb%/}"
  _pd=$(grep -E '^JDY2_DOMAIN=' "$JDY2_CONF" | tail -1 | cut -d= -f2- || true)
  [[ -n "${_pd:-}" ]] && PUBLIC_DOMAIN="$_pd"
  unset _pb _pd
fi

DB_USER=jdy2
DB_PREFIX=jdy2_
TENANT_PREFIX=jdy2_company_
MONGO_DB=jdy2_newcube

RUN_USER=nginx
RUN_GROUP=nginx

# name  port  相对路径                   db 后缀            fpm max_children  memory
APPS=(
  "gateway     8081 backend                       newcube               32 512M"
  "users       9206 services/users-service        newcube_users         8  256M"
  "company     9207 services/company-service      newcube_company       8  256M"
  "forms       9202 services/forms-service        newcube_forms         16 512M"
  "workflow    9203 services/workflow-service     newcube_workflow      8  256M"
  "rules       9204 services/rules-service        newcube_rules         8  256M"
  "print       9212 services/print-service        newcube_print         8  512M"
  "datafactory 9210 services/datafactory-service  newcube_data_factory  16 512M"
  # 2026-11-10 起：文件服务（表单图片 / 附件上传，网关 ATOMIC_OSS_URL 指它）。local 盘，文件落 services/oss-service/storage/app/public，
  # 由 5174 前端站 /storage/ 直出（04 脚本）。首次部署用 17-oss-service.sh；之后 update.sh / health.sh 按 APPS 一并处理。
  "oss         9209 services/oss-service          newcube_oss           8  256M"
)

log()  { printf '\033[1;36m[jdy2]\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[jdy2]\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31m[jdy2]\033[0m %s\n' "$*" >&2; exit 1; }

# 红线自检：任何会被写的路径必须在 /opt/jdy2 下或是 jdy2-* 配置
guard_path() {
  case "$1" in
    /opt/jdy2|/opt/jdy2/*|/etc/nginx/conf.d/jdy2-*|/etc/php-fpm.d/jdy2-*|/etc/cron.d/jdy2-*|/etc/systemd/system/jdy2-*|/etc/tmpfiles.d/jdy2-*|/run/jdy2-*|/var/log/jdy2-*|/tmp/jdy2-*) ;;
    *) die "红线：拒绝写入 $1" ;;
  esac
}
guard_db() {
  case "$1" in
    jdy2_*) ;;
    *) die "红线：拒绝操作数据库 $1" ;;
  esac
}

each_app() {   # each_app <callback>  → cb name port path dbsuffix maxc mem
  local cb="$1" line
  for line in "${APPS[@]}"; do
    # shellcheck disable=SC2086
    set -- $line
    "$cb" "$1" "$2" "$3" "$4" "$5" "$6" || return $?   # 任一服务失败即停，让调用方能 || 处理
  done
}

load_conf() {
  [[ -f "$JDY2_CONF" ]] || die "缺 $JDY2_CONF（先跑 01-prepare.sh）"
  # shellcheck disable=SC1090
  source "$JDY2_CONF"
  [[ -n "${JDY2_DB_PASS:-}" ]] || die "$JDY2_CONF 里没有 JDY2_DB_PASS"
}

# MySQL root 的连法：有 /opt/jdy2/mysql-root.cnf（600，内容 [client] / user=root / password=…）就用它；没有则照老机器的 root/root。
JDY2_MYSQL_ROOT_CNF=$JDY2_ROOT/mysql-root.cnf
if [[ -f "$JDY2_MYSQL_ROOT_CNF" ]]; then MYSQL_ROOT_ARGS=("--defaults-extra-file=$JDY2_MYSQL_ROOT_CNF"); else MYSQL_ROOT_ARGS=(-uroot -proot); fi
mysql_root() { mysql "${MYSQL_ROOT_ARGS[@]}" "$@" 2>/dev/null; }
mysqldump_root() { mysqldump "${MYSQL_ROOT_ARGS[@]}" "$@"; }   # 调用方自己决定要不要 2>/dev/null
mysql_jdy2() { load_conf; mysql -u"$DB_USER" -p"$JDY2_DB_PASS" -h127.0.0.1 "$@" 2>/dev/null; }

set_env() {   # set_env <file> <KEY> <VALUE>
  local f="$1" k="$2" v="$3"
  guard_path "$f"
  if grep -qE "^#?\s*$k=" "$f"; then
    # 用 | 做分隔，值里不能含 |；URL / 密码里不会有
    sed -i -E "s|^#?\s*$k=.*|$k=$v|" "$f"
  else
    printf '%s=%s\n' "$k" "$v" >> "$f"
  fi
}

ensure_conf_secret() {   # ensure_conf_secret <KEY> [hex_bytes]：jdy2.conf 里没有就生成一次（幂等），并把值导入当前 shell；绝不打印值
  local k="$1" n="${2:-24}"
  guard_path "$JDY2_CONF"
  if ! grep -qE "^$k=.+" "$JDY2_CONF"; then
    printf '%s=%s\n' "$k" "$(openssl rand -hex "$n")" >> "$JDY2_CONF"
    log "已生成 $k（写入 jdy2.conf）"
  fi
  # shellcheck disable=SC1090
  source "$JDY2_CONF"
}

artisan() {   # artisan <app_root> <args...>
  local root="$1"; shift
  guard_path "$root"
  (cd "$root" && php artisan "$@" --no-interaction </dev/null)
}

http_code() { curl -s -o /dev/null -m "${2:-10}" -w '%{http_code}' "$1" || true; }

# 上游 forms/workflow/rules 把一份过期的 vendor/newcube/nacos-laravel-support 实体拷贝提交进了仓库，
# 而 lock 里的 reference 与之相同，composer install 不会刷新它 → 缺新中间件类而 500。
# 统一把它换成指向 packages/ 的 symlink（composer reinstall 对 path 仓库就是建 symlink），再重建 autoload。
# 每次 git reset --hard 后都要重跑（git 会把实体目录还原回来）。
fix_vendor_links() {   # <app_root>
  local root="$1" pkg="$root/vendor/newcube/nacos-laravel-support"
  guard_path "$root"
  if [[ -d "$pkg" && ! -L "$pkg" ]]; then
    (cd "$root" && COMPOSER_ALLOW_SUPERUSER=1 composer reinstall newcube/nacos-laravel-support --no-interaction --quiet 2>&1 | tail -2) || true
  fi
  [[ -L "$pkg" ]] || { rm -rf "$pkg"; mkdir -p "$(dirname "$pkg")"; ln -s "$JDY2_BE/packages/nacos-laravel-support" "$pkg"; }
  [[ -f "$pkg/src/Http/Middleware/SetLocaleFromAcceptLanguage.php" ]] || warn "   $root：nacos 包里仍没有 SetLocaleFromAcceptLanguage（symlink 目标不对？）"
  (cd "$root" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
}
