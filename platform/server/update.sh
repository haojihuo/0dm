#!/usr/bin/env bash
# jdy2 每日自动更新：fetch → 无新提交则退出 → 备份 jdy2_* 库 → reset --hard → composer/migrate → 前端 build 原子切换 → 健康检查 → 失败回退。
#   /opt/jdy2/bin/update.sh            # cron 用
#   /opt/jdy2/bin/update.sh --force    # 没新提交也完整跑一遍（排障）
#   /opt/jdy2/bin/update.sh --dry-run  # 只 fetch 看有没有新提交
# 只碰 /opt/jdy2 与 jdy2_* 库；php-fpm / nginx 只 reload。现网 5173 不受影响。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root CI=1
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin

FORCE=0; DRY=0
for a in "$@"; do case "$a" in --force) FORCE=1;; --dry-run) DRY=1;; esac; done
BRANCH="${BRANCH:-master}"
TS() { date '+%F %T'; }
say() { printf '[%s] %s\n' "$(TS)" "$*"; }

exec 9>/run/jdy2-update.lock
flock -n 9 || { say "另一轮更新还在跑，跳过"; exit 0; }

GITC=(-c "credential.helper=store --file $JDY2_GIT_CRED")
say "========== jdy2 update start (force=$FORCE dry=$DRY)"

# ---- 1. fetch & compare -------------------------------------------------------
for d in "$JDY2_BE" "$JDY2_FE"; do git -C "$d" "${GITC[@]}" fetch -q --depth 50 origin "$BRANCH" || { say "fetch 失败：$d"; exit 1; }; done
OLD_BE=$(git -C "$JDY2_BE" rev-parse HEAD); NEW_BE=$(git -C "$JDY2_BE" rev-parse "origin/$BRANCH")
OLD_FE=$(git -C "$JDY2_FE" rev-parse HEAD); NEW_FE=$(git -C "$JDY2_FE" rev-parse "origin/$BRANCH")
BE_CHANGED=0; FE_CHANGED=0
[[ "$OLD_BE" != "$NEW_BE" ]] && BE_CHANGED=1
[[ "$OLD_FE" != "$NEW_FE" ]] && FE_CHANGED=1
say "newcube ${OLD_BE:0:7} → ${NEW_BE:0:7} (changed=$BE_CHANGED)   vueweb ${OLD_FE:0:7} → ${NEW_FE:0:7} (changed=$FE_CHANGED)"
if (( BE_CHANGED )); then git -C "$JDY2_BE" log --oneline "$OLD_BE..$NEW_BE" | sed 's/^/   be: /' | head -40; fi
if (( FE_CHANGED )); then git -C "$JDY2_FE" log --oneline "$OLD_FE..$NEW_FE" | sed 's/^/   fe: /' | head -40; fi
if (( DRY )); then say "dry-run 结束"; exit 0; fi
if (( !BE_CHANGED && !FE_CHANGED && !FORCE )); then say "无新提交，结束"; exit 0; fi

# ---- 2. backup ----------------------------------------------------------------
BK="$JDY2_BAK/$(date +%Y%m%d-%H%M%S)"; mkdir -p "$BK"
printf 'OLD_BE=%s\nOLD_FE=%s\nNEW_BE=%s\nNEW_FE=%s\n' "$OLD_BE" "$OLD_FE" "$NEW_BE" "$NEW_FE" > "$BK/commits"
DBS=$(mysql_root -N -e "SHOW DATABASES LIKE 'jdy2\\_%'")
for db in $DBS; do
  guard_db "$db"
  mysqldump_root --single-transaction --skip-lock-tables --no-tablespaces --skip-triggers --routines=false --events=false "$db" 2>/dev/null | gzip > "$BK/$db.sql.gz" \
    || { say "备份失败：$db"; exit 1; }
done
say "备份完成：$BK（$(echo "$DBS" | wc -w) 个库，$(du -sh "$BK" | cut -f1)）"
ls -1dt "$JDY2_BAK"/*/ 2>/dev/null | tail -n +8 | xargs -r rm -rf   # 只留 7 份

MIGRATED=0; FAIL=""
health_backend() {
  local bad=""
  chk() {
    local name="$1" port="$2" url
    url="http://127.0.0.1:$port/health"; [[ "$name" == gateway ]] && url="http://127.0.0.1:$port/up"
    [[ "$(http_code "$url" 15)" == 200 ]] || bad="$bad $name"
    return 0
  }
  each_app chk
  # AI 微服务不在上游 git 树里（/opt/jdy2/ai-service），不随本脚本更新，但它挂了网关的 AI 入口就是 502，一并检查
  if [[ -f "$JDY2_ROOT/ai-service/artisan" ]]; then
    [[ "$(http_code "http://127.0.0.1:${JDY2_AI_PORT:-9213}/up" 15)" == 200 ]] || bad="$bad ai"
  fi
  # 身份桥同样独立部署（/opt/jdy2/bridge-service），只检查活着；它依赖 users-service 的 overlay 路由（apply-overlay 里校验）
  if [[ -f "$JDY2_ROOT/bridge-service/artisan" ]]; then
    [[ "$(http_code "http://127.0.0.1:${JDY2_BRIDGE_PORT:-9216}/up" 15)" == 200 ]] || bad="$bad bridge"
  fi
  [[ -z "$bad" ]] || { FAIL="后端健康检查失败:$bad"; return 1; }
}

# AI 接入 overlay：上游 reset --hard 之后把新增文件和锚点小改动重新叠上去（见 apply-overlay.sh / patch-upstream.mjs）。
# 只看文件在不在、用 bash 显式调用，不依赖执行位：2026-10-20 一次 push 丢了 +x，-x 判成「没有 overlay」，
# 整轮更新没叠 overlay → 前端 build 缺依赖失败 → 回退时同样没叠 → 网关 AI 路由全没了（见实施记录坑位）。
HAS_OVERLAY=0; [[ -f "$JDY2_ROOT/overlay/patch-upstream.mjs" && -f "$JDY2_BIN/apply-overlay.sh" ]] && HAS_OVERLAY=1
apply_overlay() {   # backend|frontend
  (( HAS_OVERLAY )) || { say "overlay($1)：没有 overlay 目录或 apply-overlay.sh，跳过（若本机本该有 AI 接入，这是故障）"; return 0; }
  bash "$JDY2_BIN/apply-overlay.sh" "$1" > "$JDY2_LOG/overlay-$1.log" 2>&1 || { say "overlay($1) 失败：$(tail -3 "$JDY2_LOG/overlay-$1.log" | tr '\n' ' ')"; return 1; }
  say "overlay($1) OK"
}
health_frontend() {
  # 回退演练：JDY2_SIMULATE_FAIL=1 /opt/jdy2/bin/update.sh --force  → 走一遍完整回退（含库恢复）
  [[ -z "${JDY2_SIMULATE_FAIL:-}" ]] || { MIGRATED=1; FAIL="模拟失败（JDY2_SIMULATE_FAIL）"; return 1; }
  [[ "$(http_code "http://127.0.0.1:$FRONT_PORT/" 15)" == 200 ]] || { FAIL="前端首页非 200"; return 1; }
  [[ "$(http_code "http://127.0.0.1:$FRONT_PORT/up" 15)" == 200 ]] || { FAIL="5174 → 8081 反代失败"; return 1; }
  if [[ -n "${JDY2_DEMO_MOBILE:-}" ]]; then
    local code
    code=$(curl -s -o /dev/null -w '%{http_code}' -m 30 -X POST "http://127.0.0.1:$FRONT_PORT/api/v1/auth/login" -H 'Content-Type: application/json' -H 'Accept: application/json' \
      -d "{\"username\":\"$JDY2_DEMO_MOBILE\",\"password\":\"$JDY2_DEMO_PASS\",\"company_id\":${JDY2_DEMO_COMPANY:-2}}" || true)
    [[ "$code" == 200 ]] || { FAIL="测试账号登录返回 $code"; return 1; }
  fi
}

restore_db() {
  say "回退数据库（从 $BK 恢复）"
  for f in "$BK"/*.sql.gz; do
    local db; db=$(basename "$f" .sql.gz); guard_db "$db"
    mysql_root -e "DROP DATABASE IF EXISTS \`$db\`; CREATE DATABASE \`$db\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    gunzip -c "$f" | mysql_root "$db"
  done
}
rollback() {
  say "!!! 回退：$FAIL"
  if (( BE_CHANGED || FORCE )); then
    git -C "$JDY2_BE" reset -q --hard "$OLD_BE"
    be_apps_install || true
    apply_overlay backend || true
    (( MIGRATED )) && restore_db
    php-fpm -t >/dev/null 2>&1 && systemctl reload php-fpm
  fi
  if [[ -d "$JDY2_FE/dist.prev" ]]; then
    git -C "$JDY2_FE" reset -q --hard "$OLD_FE"
    apply_overlay frontend || true
    rm -rf "$JDY2_FE/dist.bad"; mv "$JDY2_FE/dist" "$JDY2_FE/dist.bad"; mv "$JDY2_FE/dist.prev" "$JDY2_FE/dist"
  fi
  say "========== jdy2 update FAILED (已回退到 ${OLD_BE:0:7}/${OLD_FE:0:7})"
  exit 1
}

be_apps_install() {   # composer + vendor 修复 + 权限（不跑 migrate）
  _one() { local root="$JDY2_BE/$3"
    (cd "$root" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress --quiet 2>&1 | tail -3) || return 1
    fix_vendor_links "$root"
    mkdir -p "$root/storage/logs" "$root/storage/framework/"{cache,sessions,views} "$root/bootstrap/cache"
    chmod -R a+rwX "$root/storage" "$root/bootstrap/cache"
    artisan "$root" optimize:clear >/dev/null 2>&1 || true
  }
  each_app _one
}

# ---- 3. backend ---------------------------------------------------------------
if (( BE_CHANGED || FORCE )); then
  say "后端：reset --hard → composer → migrate"
  git -C "$JDY2_BE" reset -q --hard "origin/$BRANCH"
  be_apps_install || { FAIL="composer install 失败"; rollback; }
  apply_overlay backend || { FAIL="AI overlay（网关）叠加失败：上游改了 bootstrap/providers.php 的锚点？见 $JDY2_LOG/overlay-backend.log"; rollback; }
  _mig() { local name="$1" root="$JDY2_BE/$3"
    if artisan "$root" migrate --force > "$JDY2_LOG/migrate-$name.log" 2>&1; then
      local n; n=$(grep -c 'DONE' "$JDY2_LOG/migrate-$name.log" || true)
      if (( n > 0 )); then say "   $name: $n 个迁移已执行"; MIGRATED=1; fi
    else
      FAIL="migrate 失败：$name（$JDY2_LOG/migrate-$name.log）"; return 1
    fi
    artisan "$root" optimize:clear >/dev/null 2>&1 || true
  }
  each_app _mig || rollback
  if (( BE_CHANGED )); then
    seeds=$(git -C "$JDY2_BE" diff --name-only "$OLD_BE" "$NEW_BE" -- '*/database/seeders/*' | head -20)
    [[ -z "$seeds" ]] || say "注意：上游改了 seeder，需人工判断是否 db:seed：$(echo "$seeds" | tr '\n' ' ')"
  fi
  php-fpm -t >/dev/null 2>&1 || { FAIL="php-fpm -t 失败"; rollback; }
  systemctl reload php-fpm; sleep 2
  health_backend || rollback
  say "后端 OK"
fi

# ---- 4. frontend --------------------------------------------------------------
if (( FE_CHANGED || FORCE )); then
  say "前端：reset --hard → pnpm → build"
  cd "$JDY2_FE"
  git reset -q --hard "origin/$BRANCH"
  apply_overlay frontend || { FAIL="AI overlay（前端）叠加失败：上游改了 patch.ts / routes/index.ts / list.vue / package.json 的锚点？见 $JDY2_LOG/overlay-frontend.log"; rollback; }
  # overlay 往 package.json 加了 2 个依赖，lock 对不上，所以不能 --frozen-lockfile；没变化时这一步只要几秒
  if (( FORCE || HAS_OVERLAY )) || [[ ! -d node_modules ]] || ! git diff --quiet "$OLD_FE" "$NEW_FE" -- pnpm-lock.yaml; then
    pnpm install --no-frozen-lockfile --prefer-offline 2>&1 | tail -2 || { FAIL="pnpm install 失败"; rollback; }
  fi
  rm -rf dist.new
  if ! VITE_BUILD_OUT_DIR=dist.new pnpm exec vite build > "$JDY2_LOG/vite-build.log" 2>&1 || [[ ! -f dist.new/index.html ]]; then
    FAIL="vite build 失败（$JDY2_LOG/vite-build.log）"; rollback
  fi
  rm -rf dist.prev; [[ -d dist ]] && mv dist dist.prev; mv dist.new dist; chmod -R a+rX dist
  say "前端 OK（$(find dist -type f | wc -l) 个文件）"
fi

# ---- 5. final check -----------------------------------------------------------
health_frontend || rollback
health_backend  || rollback
rm -rf "$JDY2_FE/dist.prev" "$JDY2_FE/dist.bad"
say "========== jdy2 update OK  newcube=${NEW_BE:0:7}  vueweb=${NEW_FE:0:7}"
