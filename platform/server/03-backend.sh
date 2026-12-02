#!/usr/bin/env bash
# 03：8 个后端应用 —— .env、composer install（缺 vendor 的）、key:generate、migrate、结构性 seed、storage:link。幂等。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
load_conf
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_MEMORY_LIMIT=-1 HOME=/root

LOCAL() { echo "http://127.0.0.1:$1"; }
P_GW=$(LOCAL 8081); P_FORMS=$(LOCAL 9202); P_WF=$(LOCAL 9203); P_RULES=$(LOCAL 9204)
P_USERS=$(LOCAL 9206); P_COMPANY=$(LOCAL 9207); P_DF=$(LOCAL 9210); P_PRINT=$(LOCAL 9212)
# 上游 2026-10-29 9a87983b 起：users-service 登录选企业改走 company-service GET /api/v1/internal/companies/{id}/summary，
# 两边必须共享同一个 INTERNAL_SERVICE_TOKEN（空值一律 401 → 登录页企业名退化成「公司 #id」）。只存 jdy2.conf 与两个 .env。
ensure_conf_secret JDY2_INTERNAL_SERVICE_TOKEN

common_env() {   # <envfile> <name> <port> <dbsuffix>
  local f="$1" name="$2" port="$3" db="${DB_PREFIX}$4"
  guard_db "$db"
  if [[ "$JDY2_ENV" == production ]]; then
    # 正式环境：出错不把堆栈返回给浏览器
    set_env "$f" APP_ENV production
    set_env "$f" APP_DEBUG false
    set_env "$f" LOG_LEVEL info
  else
    set_env "$f" APP_ENV local
    set_env "$f" APP_DEBUG true
    set_env "$f" LOG_LEVEL debug
  fi
  set_env "$f" APP_URL "http://127.0.0.1:$port"
  set_env "$f" LOG_CHANNEL daily
  set_env "$f" DB_CONNECTION mysql
  set_env "$f" DB_HOST 127.0.0.1
  set_env "$f" DB_PORT 3306
  set_env "$f" DB_DATABASE "$db"
  set_env "$f" DB_USERNAME "$DB_USER"
  set_env "$f" DB_PASSWORD "$JDY2_DB_PASS"
  set_env "$f" CACHE_STORE file
  set_env "$f" SESSION_DRIVER file
  set_env "$f" QUEUE_CONNECTION sync
  set_env "$f" NACOS_REGISTER_ENABLED false
  set_env "$f" NACOS_SERVER_ADDR ""
  set_env "$f" NACOS_SERVICE_IP 127.0.0.1
  set_env "$f" NACOS_SERVICE_PORT "$port"
  set_env "$f" SERVICE_PORT "$port"
  set_env "$f" SERVICE_HOST 127.0.0.1
}

app_env() {   # <name> <envfile>
  local name="$1" f="$2"
  case "$name" in
    gateway)
      set_env "$f" APP_URL "$PUBLIC_BASE"
      set_env "$f" OSS_PUBLIC_URL "$PUBLIC_BASE"
      set_env "$f" MICROSERVICES_MODE microservices
      set_env "$f" ATOMIC_MODE remote
      set_env "$f" ATOMIC_METADATA_URL "$(LOCAL 9201)"
      set_env "$f" ATOMIC_FORMS_URL "$P_FORMS"
      set_env "$f" ATOMIC_WORKFLOW_URL "$P_WF"
      set_env "$f" ATOMIC_RULES_URL "$P_RULES"
      set_env "$f" ATOMIC_ORCHESTRATION_URL "$(LOCAL 9205)"
      set_env "$f" ATOMIC_USERS_URL "$P_USERS"
      set_env "$f" ATOMIC_COMPANY_URL "$P_COMPANY"
      set_env "$f" ATOMIC_ORDERS_URL "$(LOCAL 9208)"
      set_env "$f" ATOMIC_OSS_URL "$(LOCAL 9209)"
      set_env "$f" ATOMIC_DATAFACTORY_URL "$P_DF"
      set_env "$f" ATOMIC_EDITION_URL "$(LOCAL 9211)"
      set_env "$f" ATOMIC_PRINT_URL "$P_PRINT"
      set_env "$f" MONGODB_DSN "mongodb://127.0.0.1:27017"
      set_env "$f" MONGODB_HOST 127.0.0.1
      set_env "$f" MONGODB_PORT 27017
      set_env "$f" MONGODB_DATABASE "$MONGO_DB"
      set_env "$f" TENANT_DB_ENABLED false
      set_env "$f" TENANT_DB_AUTO_PROVISION true
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      set_env "$f" MOCK_DESIGNER_USER_ENABLED false
      set_env "$f" OSS_DEFAULT_DRIVER local
      set_env "$f" OSS_LOCAL_DISK public
      grep -qE '^CRON_CALLBACK_SECRET=.+' "$f" || set_env "$f" CRON_CALLBACK_SECRET "$(openssl rand -hex 16)"
      ;;
    users)
      set_env "$f" COMPANY_SERVICE_URL "$P_COMPANY"
      set_env "$f" COMPANY_SERVICE_TIMEOUT 10
      set_env "$f" COMPANY_SERVICE_PROVISION_TIMEOUT 60
      set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
      if [[ "$JDY2_ENV" == production ]]; then
        # 正式环境：不设固定验证码；短信走短信宝（上游 config/sms.php 只有这一个真发短信的驱动），账号来自 jdy2.conf 的
        # JDY2_SMS_BAO_USER / JDY2_SMS_BAO_PASSWORD（短信宝登录密码的 32 位小写 MD5）/ JDY2_SMS_BAO_SIGNATURE（可选）。
        # 没填就先用 log：验证码只写进 users-service 的日志，没人收得到短信（只够管理员翻日志注册第一个账号）。
        set_env "$f" SMS_FIXED_CODE ""
        if [[ -n "${JDY2_SMS_BAO_USER:-}" && -n "${JDY2_SMS_BAO_PASSWORD:-}" ]]; then
          set_env "$f" SMS_DRIVER smsbao
          set_env "$f" SMS_BAO_USER "$JDY2_SMS_BAO_USER"
          set_env "$f" SMS_BAO_PASSWORD "$JDY2_SMS_BAO_PASSWORD"
          if [[ -n "${JDY2_SMS_BAO_SIGNATURE:-}" ]]; then set_env "$f" SMS_BAO_SIGNATURE "$JDY2_SMS_BAO_SIGNATURE"; fi
        else
          set_env "$f" SMS_DRIVER log
          warn "   jdy2.conf 没填 JDY2_SMS_BAO_USER / JDY2_SMS_BAO_PASSWORD：短信验证码只写日志、不真发，对外之前要填好重跑本脚本"
        fi
        # 代开账号（身份桥推过来的成员等）的默认密码：随机生成一次存 jdy2.conf，不用固定值
        ensure_conf_secret JDY2_PROVISION_PASSWORD 9
        set_env "$f" DEFAULT_PROVISION_PASSWORD "$JDY2_PROVISION_PASSWORD"
      else
        set_env "$f" SMS_DRIVER log
        set_env "$f" SMS_FIXED_CODE 123456
        set_env "$f" DEFAULT_PROVISION_PASSWORD demo123456
      fi
      ;;
    company)
      set_env "$f" USERS_SERVICE_URL "$P_USERS"
      set_env "$f" RULES_SERVICE_URL "$P_RULES"
      set_env "$f" PLATFORM_BACKEND_URL "$P_GW"
      set_env "$f" WEIXIN_DOMAIN_VERIFY_BASE_URL "$P_GW"
      set_env "$f" OSS_PUBLIC_URL "$PUBLIC_BASE"
      set_env "$f" PLATFORM_COMPANY_ID 1
      set_env "$f" INTERNAL_SERVICE_TOKEN "$JDY2_INTERNAL_SERVICE_TOKEN"
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      set_env "$f" TENANT_MYSQL_TEMPLATE_CONNECTION mysql
      set_env "$f" TENANT_MONGODB_ENABLED false
      set_env "$f" MONGODB_HOST 127.0.0.1
      set_env "$f" MONGODB_PORT 27017
      ;;
    forms)
      set_env "$f" WORKFLOW_SERVICE_URL "$P_WF"
      set_env "$f" ATOMIC_WORKFLOW_URL "$P_WF"
      set_env "$f" ATOMIC_COMPANY_URL "$P_COMPANY"
      set_env "$f" TENANT_DB_ENABLED true
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      ;;
    workflow)
      set_env "$f" TENANT_DB_ENABLED true
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      ;;
    rules) ;;
    oss)
      # 文件落本地 public 盘；access_url = OSS_PUBLIC_URL/storage/<key>，由 5174 前端站 location ^~ /storage/ 直出（见 04）
      set_env "$f" OSS_PUBLIC_URL "$PUBLIC_BASE"
      set_env "$f" OSS_DEFAULT_DRIVER local
      set_env "$f" OSS_LOCAL_DISK public
      set_env "$f" FILESYSTEM_DISK local
      # raw_token 两边默认值相同（newcube-oss-raw）；网关若显式配了就跟着配
      local raw; raw=$(grep -E '^OSS_RAW_TOKEN=.+' "$JDY2_BE/backend/.env" 2>/dev/null | head -1 | cut -d= -f2- || true)
      [[ -n "$raw" ]] && set_env "$f" OSS_RAW_TOKEN "$raw"
      ;;
    print)
      set_env "$f" ATOMIC_FORMS_URL "$P_FORMS"
      set_env "$f" ATOMIC_COMPANY_URL "$P_COMPANY"
      set_env "$f" TENANT_DB_ENABLED true
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      # 打印模板正文存 Mongo（库名 = 租户库名 jdy2_company_N，与现网 company_N 不同库）；关了会 503，AI 发布打印模板也会失败
      set_env "$f" TENANT_MONGODB_ENABLED true
      set_env "$f" MONGODB_HOST 127.0.0.1
      ;;
    datafactory)
      set_env "$f" ATOMIC_COMPANY_URL "$P_COMPANY"
      set_env "$f" ATOMIC_FORMS_URL "$P_FORMS"
      set_env "$f" ATOMIC_OSS_URL "$(LOCAL 9209)"
      set_env "$f" TENANT_DB_ENABLED true
      set_env "$f" TENANT_DB_PREFIX "$TENANT_PREFIX"
      set_env "$f" CRON_SYNC_ENABLED false
      set_env "$f" DF_REQUIRE_COMPANY_HEADER false
      set_env "$f" MONGODB_HOST 127.0.0.1
      set_env "$f" MONGODB_DF_DATABASE "${DB_PREFIX}newcube_datafactory"
      set_env "$f" REDIS_HOST 127.0.0.1
      ;;
  esac
}

composer_install() {   # <root>
  local root="$1"
  # 上游把 vendor 的一部分提交进了仓库（不完整，autoload 会炸），所以不管有没有 vendor 都跑一次 composer install，按 lock 补齐
  echo "   composer install ..."
  if ! (cd "$root" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5); then
    warn "   composer 直连失败，切阿里镜像重试"
    composer config -g repos.packagist composer https://mirrors.aliyun.com/composer/
    (cd "$root" && composer install --no-dev --prefer-dist --optimize-autoloader --no-progress 2>&1 | tail -5)
  fi
  (cd "$root" && php -r 'require "vendor/autoload.php"; echo "   autoload OK\n";') || die "composer install 失败：$root"
}

seed_for() {   # <name> <root>
  local name="$1" root="$2"
  case "$name" in
    gateway)
      artisan "$root" db:seed --class=PlatformMenuTemplateSeeder --force
      artisan "$root" db:seed --class=PlatformPermDomainSeeder --force ;;
    rules)   artisan "$root" db:seed --class=PlanSeeder --force ;;
    print)   artisan "$root" db:seed --class=PrintTemplatePresetSeeder --force ;;
  esac
}

setup_one() {   # name port path dbsuffix maxc mem
  local name="$1" port="$2" path="$3" dbsfx="$4"
  local root="$JDY2_BE/$path" f
  f="$root/.env"
  # ONLY_APP=oss ./03-backend.sh → 只处理一个应用（新增服务首次部署用，省得 8 个 composer install 都跑一遍）
  if [[ -n "${ONLY_APP:-}" && "$name" != "$ONLY_APP" ]]; then return 0; fi
  log "== $name  ($path  :$port  ${DB_PREFIX}$dbsfx)"
  [[ -f "$root/artisan" ]] || die "不是 Laravel 目录：$root"
  [[ -f "$f" ]] || cp "$root/.env.example" "$f"
  common_env "$f" "$name" "$port" "$dbsfx"
  app_env "$name" "$f"
  composer_install "$root"
  fix_vendor_links "$root"
  mkdir -p "$root/storage/logs" "$root/storage/framework/"{cache,sessions,views} "$root/bootstrap/cache"
  chmod -R a+rwX "$root/storage" "$root/bootstrap/cache"
  if ! grep -qE '^APP_KEY=base64:' "$f"; then artisan "$root" key:generate --force >/dev/null; echo "   APP_KEY 已生成"; fi
  artisan "$root" optimize:clear >/dev/null
  echo "   migrate ..."
  if artisan "$root" migrate --force > "$JDY2_LOG/migrate-$name.log" 2>&1; then
    grep -E 'DONE|Nothing' "$JDY2_LOG/migrate-$name.log" | tail -2
    seed_for "$name" "$root" 2>&1 | tail -3 || { warn "   seed 失败：$name（见日志）"; FAILED+=("$name:seed"); }
  else
    warn "   migrate 失败：$name（详见 $JDY2_LOG/migrate-$name.log）"
    grep -m1 -A3 'FAIL' "$JDY2_LOG/migrate-$name.log" || true
    FAILED+=("$name:migrate")
  fi
  if [[ "$name" == gateway || "$name" == oss ]]; then artisan "$root" storage:link 2>&1 | tail -1 || true; fi
  chmod -R a+rwX "$root/storage" "$root/bootstrap/cache"
  echo "   表数: $(mysql_jdy2 -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${DB_PREFIX}$dbsfx'")"
}

FAILED=()
each_app setup_one
log "跑完 $(date '+%F %T')；失败项：${FAILED[*]:-无}"
echo JDY2_03_DONE
