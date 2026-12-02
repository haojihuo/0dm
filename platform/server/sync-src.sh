#!/usr/bin/env bash
# 把仓库（默认 /opt/jdy2/src，就是本脚本所在的那份 git clone）里的东西同步到运行位置。幂等。
#   bash /opt/jdy2/src/server/sync-src.sh              # 全部：脚本 + overlay + 四个自有服务
#   bash /opt/jdy2/src/server/sync-src.sh bin          # 只同步脚本（→ /opt/jdy2/bin，含 seed/、entry/）
#   bash /opt/jdy2/src/server/sync-src.sh overlay      # 只同步 overlay（→ /opt/jdy2/overlay，镜像）
#   bash /opt/jdy2/src/server/sync-src.sh ai-service   # 只同步一个服务（ai-service / weboffice-service / survey-service / bridge-service / hardsys）
# 只拷文件，不重启、不迁移：同步完按提示重跑对应编号的脚本。
# 服务目录用镜像方式同步（仓库里删掉的文件这边也删），但不动服务器上自己生成的东西：
#   .env、vendor、node_modules、storage、bootstrap/cache、dist。
# 写死系统（hardsys）默认不同步（这次不部署），要用时单独指定。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
command -v rsync >/dev/null 2>&1 || die "没有 rsync（dnf install rsync）"

SRC=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
[[ -f "$SRC/server/lib.sh" && -d "$SRC/overlay" ]] || die "$SRC 不像是本仓库的根目录"
[[ "$SRC" != "$JDY2_ROOT" ]] || die "仓库不能直接 clone 在 $JDY2_ROOT，放到 $JDY2_ROOT/src"
SERVICES=(ai-service weboffice-service survey-service bridge-service)

sync_bin() {
  guard_path "$JDY2_BIN"
  mkdir -p "$JDY2_BIN"
  install -m 755 "$SRC"/server/*.sh "$JDY2_BIN/"
  for d in seed entry; do
    [[ -d "$SRC/server/$d" ]] && rsync -a --delete "$SRC/server/$d/" "$JDY2_BIN/$d/"
  done
  log "脚本 → $JDY2_BIN（$(ls "$JDY2_BIN"/*.sh | wc -l) 个）"
}

sync_overlay() {
  guard_path "$JDY2_ROOT/overlay"
  mkdir -p "$JDY2_ROOT/overlay"
  rsync -a --delete "$SRC/overlay/" "$JDY2_ROOT/overlay/"
  log "overlay → $JDY2_ROOT/overlay（$(find "$JDY2_ROOT/overlay" -type f | wc -l) 个文件）；接着跑：apply-overlay.sh all，再 05-frontend.sh"
}

sync_service() {   # <name>
  local name="$1" dst="$JDY2_ROOT/$1"
  [[ -d "$SRC/$name" ]] || die "仓库里没有 $name"
  guard_path "$dst"
  mkdir -p "$dst"
  rsync -a --delete \
    --exclude '/.env' --exclude '/storage' --exclude '/bootstrap/cache' --exclude '/.env.secrets' --exclude '/workspaces' \
    --exclude 'vendor' --exclude 'node_modules' --exclude 'dist' --exclude '.phpunit.result.cache' --exclude '.phpunit.cache' \
    "$SRC/$name/" "$dst/"
  case "$name" in
    ai-service)        log "$name → $dst；接着跑：08-ai-service.sh，再 18-ai-tool-worker.sh（让队列 worker 换上新代码）" ;;
    weboffice-service) log "$name → $dst；接着跑：09-weboffice-service.sh" ;;
    survey-service)    log "$name → $dst；接着跑：11-survey-service.sh" ;;
    bridge-service)    log "$name → $dst；接着跑：12-bridge-service.sh" ;;
    hardsys)           log "$name → $dst；接着跑：10-hardsys.sh" ;;
  esac
}

case "${1:-all}" in
  all)     sync_bin; sync_overlay; for s in "${SERVICES[@]}"; do sync_service "$s"; done ;;
  bin)     sync_bin ;;
  overlay) sync_overlay ;;
  ai-service|weboffice-service|survey-service|bridge-service|hardsys) sync_service "$1" ;;
  *) die "用法：sync-src.sh [all|bin|overlay|ai-service|weboffice-service|survey-service|bridge-service|hardsys]" ;;
esac
log "仓库版本：$(git -C "$SRC" log -1 --format='%h %cd' --date=short 2>/dev/null || echo '?')"
