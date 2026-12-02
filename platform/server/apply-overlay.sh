#!/usr/bin/env bash
# 把 AI 接入的 overlay 叠到上游代码上（幂等；每次 git reset --hard 之后都要重跑）。
#   /opt/jdy2/bin/apply-overlay.sh            # 后端 + 前端
#   /opt/jdy2/bin/apply-overlay.sh backend    # 只叠网关
#   /opt/jdy2/bin/apply-overlay.sh frontend   # 只叠前端（不装依赖、不构建）
#   /opt/jdy2/bin/apply-overlay.sh --check    # 只检查锚点还在不在，不写
#
# overlay 目录：/opt/jdy2/overlay/{newcube,vueweb}/ 是整文件新增（rsync 叠上去），
#               /opt/jdy2/overlay/patch-upstream.mjs 是对上游 5 个文件的锚点式小改动（见该文件头部清单）。
# 只写 /opt/jdy2/newcube、/opt/jdy2/vueweb；现网 /opt/jdy 一个字节不碰。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

OVERLAY=$JDY2_ROOT/overlay
PATCHER=$OVERLAY/patch-upstream.mjs
[[ -f "$PATCHER" ]] || die "缺 $PATCHER（先 push overlay）"

WHAT="${1:-all}"
CHECK=""
[[ "$WHAT" == "--check" ]] && { WHAT=all; CHECK=--check; }

do_backend() {
  guard_path "$JDY2_BE"
  if [[ -z "$CHECK" ]]; then
    rsync -a "$OVERLAY/newcube/" "$JDY2_BE/"
    log "overlay/backend：已复制 $(find "$OVERLAY/newcube" -type f | wc -l) 个新文件到 $JDY2_BE"
  fi
  node "$PATCHER" --newcube "$JDY2_BE" $CHECK
  [[ -n "$CHECK" ]] && return 0
  # 网关 .env：AI 服务地址 + 内部令牌（令牌只存在 /opt/jdy2/jdy2.conf 与两个 .env 里）
  load_conf
  [[ -n "${JDY2_AI_INTERNAL_TOKEN:-}" ]] || die "$JDY2_CONF 里没有 JDY2_AI_INTERNAL_TOKEN（先跑 08-ai-service.sh）"
  local env="$JDY2_BE/backend/.env"
  set_env "$env" ATOMIC_AI_URL "http://127.0.0.1:${JDY2_AI_PORT:-9213}"
  set_env "$env" AI_INTERNAL_TOKEN "$JDY2_AI_INTERNAL_TOKEN"
  set_env "$env" AI_HIDE_MANAGED_FROM_CUBE "${JDY2_AI_HIDE_MANAGED:-true}"
  # WebOffice 微服务（09-weboffice-service.sh）：网关 /api/v1/weboffice/* 透传目标
  set_env "$env" ATOMIC_WEBOFFICE_URL "http://127.0.0.1:${JDY2_WEBOFFICE_PORT:-9214}"
  # 写死系统控制面（10-hardsys.sh）：网关 /api/v1/hardsys/* 透传目标 + 桥接口令 + /users/menu 注入开关
  set_env "$env" ATOMIC_HARDSYS_URL "http://127.0.0.1:${JDY2_HARDSYS_PORT:-9301}"
  if [[ -n "${JDY2_HS_BRIDGE_TOKEN:-}" ]]; then
    set_env "$env" HS_BRIDGE_TOKEN "$JDY2_HS_BRIDGE_TOKEN"
  else
    warn "$JDY2_CONF 里没有 JDY2_HS_BRIDGE_TOKEN（还没跑 10-hardsys.sh？）：网关→控制面暂不带桥接口令"
  fi
  set_env "$env" HS_MENU_INJECT "${JDY2_HS_MENU_INJECT:-true}"
  # 问卷微服务（11-survey-service.sh）：网关 /api/v1/survey/* 与公开 /api/v1/survey-public/* 透传目标 + 菜单注入开关
  set_env "$env" ATOMIC_SURVEY_URL "http://127.0.0.1:${JDY2_SURVEY_PORT:-9215}"
  set_env "$env" SURVEY_MENU_INJECT "${JDY2_SURVEY_MENU_INJECT:-true}"
  # 身份桥（12-bridge-service.sh）：网关套餐中心 / 只读守卫查「企业是否绑定普惠智巡 + TENANT_PLAN 快照」（契约 v1.2 §4.5）
  if [[ -n "${JDY2_BRIDGE_INTERNAL_TOKEN:-}" ]]; then
    set_env "$env" ATOMIC_BRIDGE_URL "http://127.0.0.1:${JDY2_BRIDGE_PORT:-9216}"
    set_env "$env" BRIDGE_INTERNAL_TOKEN "$JDY2_BRIDGE_INTERNAL_TOKEN"
    set_env "$env" BRIDGE_PLAN_LOCK_ENFORCE "${JDY2_BRIDGE_PLAN_LOCK_ENFORCE:-true}"
  fi
  # 微信小程序能力桥（MpBridgeServiceProvider）：小程序码 / 订阅消息 / openid 绑定。AppSecret 只从 jdy2.conf 来，
  # 用户没填 JDY2_MP_APPSECRET 时路由照常注册、接口回 503 MP_NOT_CONFIGURED，小程序端静默降级。
  set_env "$env" MP_APPID "${JDY2_MP_APPID:-wxba92874b21b0c65f}"
  set_env "$env" MP_APPSECRET "${JDY2_MP_APPSECRET:-}"
  set_env "$env" MP_ENV_VERSION "${JDY2_MP_ENV_VERSION:-trial}"
  local mp_tmpl="${JDY2_MP_SUBSCRIBE_TEMPLATES:-}"; [[ -n "$mp_tmpl" ]] || mp_tmpl='{}'
  echo "$mp_tmpl" | php -r 'exit(is_array(json_decode(stream_get_contents(STDIN), true)) ? 0 : 1);' || die "JDY2_MP_SUBSCRIBE_TEMPLATES 不是合法 JSON 对象（形如 {\"survey_result\":\"模板id\",\"message\":\"模板id\"}）"
  set_env "$env" MP_SUBSCRIBE_TEMPLATES "'$mp_tmpl'"      # .env 里单引号包起来，JSON 的双引号才不被 dotenv 吃掉
  [[ -n "${JDY2_MP_APPSECRET:-}" ]] || warn "$JDY2_CONF 里没有 JDY2_MP_APPSECRET：小程序码 / 订阅消息接口会回 503（填好后重跑本脚本即可）"
  (cd "$JDY2_BE/backend" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
  artisan "$JDY2_BE/backend" optimize:clear >/dev/null 2>&1 || true
  local n; n=$(artisan "$JDY2_BE/backend" route:list --path=ai-generator 2>/dev/null | grep -c 'ai-generator' || true)
  (( n >= 3 )) || die "网关里没看到 ai-generator 路由（providers.php 注入失败？）"
  local w; w=$(artisan "$JDY2_BE/backend" route:list --path=weboffice 2>/dev/null | grep -c 'weboffice' || true)
  (( w >= 1 )) || die "网关里没看到 weboffice 路由（WebOfficeBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  local h; h=$(artisan "$JDY2_BE/backend" route:list --path=hardsys 2>/dev/null | grep -c 'hardsys' || true)
  (( h >= 1 )) || die "网关里没看到 hardsys 路由（HardsysBridgeServiceProvider 没注册？）"
  local s; s=$(artisan "$JDY2_BE/backend" route:list --path=survey 2>/dev/null | grep -c 'survey' || true)
  (( s >= 2 )) || die "网关里没看到 survey / survey-public 路由（SurveyBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  local pc; pc=$(artisan "$JDY2_BE/backend" route:list --path=plan-center 2>/dev/null | grep -c 'plan-center/overview' || true)
  (( pc >= 1 )) || die "网关里没看到 plan-center/overview 路由（PlanCenterBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  local mpn; mpn=$(artisan "$JDY2_BE/backend" route:list --path=mp/ 2>/dev/null | grep -cE 'mp/(config|session|wxacode|subscribe|notify)' || true)
  (( mpn >= 5 )) || die "网关里只看到 $mpn 条 mp/* 路由（预期 5，MpBridgeServiceProvider 没被 AiBridgeServiceProvider 带起来？）"
  log "overlay/backend：网关 ai-generator 路由 $n 条、weboffice 路由 $w 条、hardsys 路由 $h 条、survey 路由 $s 条、plan-center 路由 $pc 条、mp 路由 $mpn 条，OK"
  # 微信小程序：网关 AuthEngineController 三处 client 校验必须已放行 miniprogram（patch-upstream.mjs 片段替换）
  local aec="$JDY2_BE/backend/app/Http/Controllers/Api/V1/AuthEngineController.php"
  local mp; mp=$(grep -c "in:pc,h5,miniprogram'" "$aec" 2>/dev/null || true)
  (( mp >= 3 )) || die "网关 AuthEngineController 里 miniprogram client 放行只有 $mp 处（预期 3，patch-upstream.mjs 片段失效？）"
  php -l "$aec" >/dev/null 2>&1 || die "网关 AuthEngineController.php 语法检查失败"
  log "overlay/backend：网关 auth client 校验放行 miniprogram $mp 处，OK"

  # 上游 2026-10-29 9a87983b 起：GET /api/v1/companies/{id} 要用户 Bearer，users-service 登录选企业改走
  # GET /api/v1/internal/companies/{id}/summary，头 X-Internal-Service-Token 必须等于两边 .env 的 INTERNAL_SERVICE_TOKEN，
  # 空值一律 401 → 登录页企业名退化成「公司 #id」（2026-11-05 5174 实际踩到）。.env 不在 git 里，reset 不会丢，但新装 / 漏写时这里兜底。
  ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN
  local svc
  for svc in users-service company-service; do
    [[ -f "$JDY2_BE/services/$svc/.env" ]] && set_env "$JDY2_BE/services/$svc/.env" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
  done
  # ai-service 报告封面取企业名也走这个内部接口（CompanyProbe::companyName）
  if [[ -f "$JDY2_ROOT/ai-service/.env" ]]; then
    set_env "$JDY2_ROOT/ai-service/.env" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
    artisan "$JDY2_ROOT/ai-service" optimize:clear >/dev/null 2>&1 || true
  fi

  # 套餐中心：company-service 的 GET /api/v1/internal/plan-center/usage（BridgeCompanyServiceProvider 注册，与身份桥无关，始终检查）
  local compsvc="$JDY2_BE/services/company-service"
  if [[ -f "$compsvc/.env" ]]; then
    (cd "$compsvc" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
    artisan "$compsvc" optimize:clear >/dev/null 2>&1 || true
    local u; u=$(artisan "$compsvc" route:list --path=internal/plan-center 2>/dev/null | grep -c 'plan-center/usage' || true)
    (( u >= 1 )) || die "company-service 里没看到 internal/plan-center/usage 路由（BridgeCompanyServiceProvider 注入失败？）"
    log "overlay/backend：company-service plan-center usage 路由 $u 条，OK"
    # 内部摘要接口带口令必须 200（上游老版本没有这条路由时是 404，也放行）
    local sm; sm=$(curl -s -m 5 -o /dev/null -w '%{http_code}' -H "X-Internal-Service-Token: $JDY2_INTERNAL_SERVICE_TOKEN" \
      "http://127.0.0.1:9207/api/v1/internal/companies/1/summary" || true)
    case "$sm" in
      200) log "overlay/backend：company-service internal/companies/1/summary 带 INTERNAL_SERVICE_TOKEN → 200，OK" ;;
      404) log "overlay/backend：上游还没有 internal/companies/{id}/summary（老版本），跳过" ;;
      *)   warn "company-service internal/companies/1/summary 带口令回 $sm（预期 200）：登录页企业名会变成「公司 #id」，查两边 .env 的 INTERNAL_SERVICE_TOKEN" ;;
    esac
  fi

  # 微信小程序：users-service AuthConstants::passwordAuthClients() 必须已放行 miniprogram（patch-upstream.mjs 锚点），
  # 否则小程序账密登录 422「选中的client无效」。opcache 开了 validate_timestamps，改完文件无需 reload。
  local users="$JDY2_BE/services/users-service"
  local ac="$users/app/Domain/Auth/AuthConstants.php"
  if [[ -f "$ac" ]]; then
    grep -q 'jdy2-overlay: miniprogram password login' "$ac" || die "users-service AuthConstants 里没看到 miniprogram 白名单（patch-upstream.mjs 锚点失效？）"
    php -l "$ac" >/dev/null 2>&1 || die "users-service AuthConstants.php 语法检查失败（锚点插入位置不对？）"
    artisan "$users" optimize:clear >/dev/null 2>&1 || true
    log "overlay/backend：users-service 账密登录 client 白名单含 miniprogram，OK"
  fi

  # 身份桥（12-bridge-service.sh）：users-service 叠了 BridgeTokenServiceProvider（providers.php 锚点 + 新文件），
  # 要写内部口令、刷自动加载与缓存，并确认 POST /api/v1/internal/bridge/issue-token 在。bridge-service 没装时跳过。
  if [[ -n "${JDY2_BRIDGE_INTERNAL_TOKEN:-}" && -f "$users/.env" ]]; then
    set_env "$users/.env" BRIDGE_INTERNAL_TOKEN "$JDY2_BRIDGE_INTERNAL_TOKEN"
    (cd "$users" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
    artisan "$users" optimize:clear >/dev/null 2>&1 || true
    local b; b=$(artisan "$users" route:list --path=internal/bridge 2>/dev/null | grep -c 'issue-token' || true)
    (( b >= 1 )) || die "users-service 里没看到 internal/bridge/issue-token 路由（BridgeTokenServiceProvider 注入失败？）"
    local p; p=$(artisan "$users" route:list --path=internal/bridge 2>/dev/null | grep -c 'provision-enterprise' || true)
    (( p >= 1 )) || die "users-service 里没看到 internal/bridge/provision-enterprise 路由（BridgeProvisionController 没叠上？）"
    log "overlay/backend：users-service issue-token 路由 $b 条、provision-enterprise 路由 $p 条，OK"
    # company-service：BridgeCompanyServiceProvider（providers.php 锚点 + 新文件）→ GET /api/v1/internal/bridge/companies（契约 v1.1 §4b 按名搜企业）
    local comp="$JDY2_BE/services/company-service"
    if [[ -f "$comp/.env" ]]; then
      set_env "$comp/.env" BRIDGE_INTERNAL_TOKEN "$JDY2_BRIDGE_INTERNAL_TOKEN"
      (cd "$comp" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
      artisan "$comp" optimize:clear >/dev/null 2>&1 || true
      local c; c=$(artisan "$comp" route:list --path=internal/bridge 2>/dev/null | grep -c 'internal/bridge/companies' || true)
      (( c >= 1 )) || die "company-service 里没看到 internal/bridge/companies 路由（BridgeCompanyServiceProvider 注入失败？）"
      log "overlay/backend：company-service bridge companies 路由 $c 条，OK"
    fi
  else
    log "overlay/backend：jdy2.conf 没有 JDY2_BRIDGE_INTERNAL_TOKEN（还没跑 12-bridge-service.sh），跳过 users-service 桥接检查"
  fi
}

do_frontend() {
  guard_path "$JDY2_FE"
  if [[ -z "$CHECK" ]]; then
    rsync -a "$OVERLAY/vueweb/" "$JDY2_FE/"
    log "overlay/frontend：已复制 $(find "$OVERLAY/vueweb" -type f | wc -l) 个新文件到 $JDY2_FE"
  fi
  node "$PATCHER" --vueweb "$JDY2_FE" $CHECK
}

case "$WHAT" in
  all)      do_backend; do_frontend ;;
  backend)  do_backend ;;
  frontend) do_frontend ;;
  *) die "用法: apply-overlay.sh [all|backend|frontend|--check]" ;;
esac
