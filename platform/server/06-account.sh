#!/usr/bin/env bash
# 06：无限测试账号 —— ① UNLIMITED 套餐（从现网 newcube_rules 只读复制 plan 100 三张表的行）
#      ② 走真实接口注册 13900001111 / demo123456（SMS_FIXED_CODE）③ 建企业时直接指定 plan_id=100 ④ 验证登录与配额
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
load_conf
[[ "$JDY2_ENV" != production ]] || die "正式环境（JDY2_ENV=production）不建这个测试账号：它的密码是写在脚本里的固定值，而且要靠固定验证码注册"
GW="http://127.0.0.1:$GW_PORT"
MOBILE=13900001111
PASS=demo123456
UNAME=demo
CNAME="无限测试企业"
CCODE="UNLIMITED-JDY2"
PLAN=100
RULES_DB=${DB_PREFIX}newcube_rules; guard_db "$RULES_DB"
COMP_DB=${DB_PREFIX}newcube_company; guard_db "$COMP_DB"
USERS_DB=${DB_PREFIX}newcube_users; guard_db "$USERS_DB"

J() { php -r '$j=json_decode(stream_get_contents(STDIN),true); $k=explode(".",$argv[1]); $v=$j; foreach($k as $p){ if(!is_array($v)||!array_key_exists($p,$v)){echo ""; exit;} $v=$v[$p]; } echo is_scalar($v)?$v:json_encode($v,JSON_UNESCAPED_UNICODE);' "$1"; }
POST() { curl -s -m 60 -X POST "$GW$1" -H 'Content-Type: application/json' -H 'Accept: application/json' ${3:+-H "Authorization: Bearer $3"} -d "$2"; }

log "1) UNLIMITED 套餐 → $RULES_DB（只读复制现网 plan $PLAN）"
if [[ "$(mysql_root -N -e "SELECT COUNT(*) FROM $RULES_DB.plans WHERE id=$PLAN")" == "0" ]]; then
  if [[ -n "$(mysql_root -N -e "SHOW DATABASES LIKE 'newcube_rules'")" ]]; then
    mysqldump_root --no-create-info --no-tablespaces --skip-triggers --skip-lock-tables --complete-insert \
      --where="id=$PLAN" newcube_rules plans 2>/dev/null | mysql_root "$RULES_DB"
    mysqldump_root --no-create-info --no-tablespaces --skip-triggers --skip-lock-tables --complete-insert \
      --where="plan_id=$PLAN" newcube_rules plan_quotas plan_features 2>/dev/null | mysql_root "$RULES_DB"
  else
    # 新机器没有现网库：用脚本旁边的种子（2026-11-18 从老机器 jdy2_newcube_rules 导出的 plan 100 三张表的行）
    SEED="$(dirname "${BASH_SOURCE[0]}")/seed/plan-unlimited.sql"
    [[ -s "$SEED" ]] || die "本机没有 newcube_rules 库，也没有种子文件 $SEED（把仓库的 server/seed 目录拷到 $JDY2_BIN/seed）"
    mysql_root "$RULES_DB" < "$SEED" || die "灌套餐种子失败（主键撞了上游新加的预置套餐？手工执行一遍看报错）"
  fi
fi
mysql_root -e "SELECT id,code,name,default_days,grace_days,status FROM $RULES_DB.plans WHERE id=$PLAN; SELECT quota_key,quota_value FROM $RULES_DB.plan_quotas WHERE plan_id=$PLAN ORDER BY quota_key"
(cd "$JDY2_BE/services/rules-service" && php artisan optimize:clear >/dev/null)

log "2) 注册 $MOBILE（固定验证码）"
if [[ "$(mysql_root -N -e "SELECT COUNT(*) FROM $USERS_DB.users WHERE mobile='$MOBILE'")" == "0" ]]; then
  r=$(POST /api/v1/auth/sms/send "{\"mobile\":\"$MOBILE\",\"scene\":\"register\"}"); echo "   sms/send → $(echo "$r" | head -c 200)"
  r=$(POST /api/v1/auth/register "{\"username\":\"$UNAME\",\"mobile\":\"$MOBILE\",\"code\":\"123456\",\"password\":\"$PASS\"}"); echo "   register → $(echo "$r" | head -c 300)"
else
  echo "   用户已存在，跳过注册"
fi
UID_=$(mysql_root -N -e "SELECT id FROM $USERS_DB.users WHERE mobile='$MOBILE'"); [[ -n "$UID_" ]] || die "注册失败"
echo "   user_id=$UID_"

log "3) 建企前会话 → 创建企业（plan_id=$PLAN）"
CID=$(mysql_root -N -e "SELECT id FROM $COMP_DB.companies WHERE code='$CCODE' LIMIT 1")
if [[ -z "$CID" ]]; then
  r=$(POST /api/v1/auth/prelogin-session "{\"username\":\"$MOBILE\",\"password\":\"$PASS\"}")
  T=$(echo "$r" | J token); [[ -n "$T" ]] || die "prelogin-session 没拿到 token：$(echo "$r" | head -c 300)"
  r=$(POST /api/v1/auth/create-enterprise "{\"name\":\"$CNAME\",\"code\":\"$CCODE\",\"plan_id\":$PLAN}" "$T")
  echo "   create-enterprise → $(echo "$r" | head -c 400)"
  CID=$(mysql_root -N -e "SELECT id FROM $COMP_DB.companies WHERE code='$CCODE' LIMIT 1")
fi
[[ -n "$CID" ]] || die "企业没建起来"
echo "   company_id=$CID"
mysql_root -e "SELECT id,name,code,plan_id,status,provision_status FROM $COMP_DB.companies WHERE id=$CID; SELECT plan_id,plan_code,status,expires_at,is_current FROM $COMP_DB.company_subscriptions WHERE company_id=$CID"
echo "   租户库: $(mysql_root -N -e "SHOW DATABASES LIKE '${TENANT_PREFIX}${CID}'") ($(mysql_root -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='${TENANT_PREFIX}${CID}'") 张表)"

log "4) 正式登录 → /auth/me → 系统列表"
r=$(POST /api/v1/auth/login "{\"username\":\"$MOBILE\",\"password\":\"$PASS\",\"company_id\":$CID}")
T=$(echo "$r" | J token); [[ -n "$T" ]] || die "login 失败：$(echo "$r" | head -c 300)"
echo "   token=${T:0:12}…"
echo "   /auth/me → $(curl -s -m 30 "$GW/api/v1/auth/me" -H 'Accept: application/json' -H "Authorization: Bearer $T" | head -c 300)"
echo "   /system-apps/accessible → HTTP $(curl -s -o /dev/null -w '%{http_code}' -m 30 "$GW/api/v1/system-apps/accessible" -H 'Accept: application/json' -H "Authorization: Bearer $T")"
echo "   /users/menu → HTTP $(curl -s -o /dev/null -w '%{http_code}' -m 30 "$GW/api/v1/users/menu" -H 'Accept: application/json' -H "Authorization: Bearer $T")"
echo "   经 5174 同源反代登录 → HTTP $(curl -s -o /dev/null -w '%{http_code}' -m 30 -X POST "http://127.0.0.1:$FRONT_PORT/api/v1/auth/login" -H 'Content-Type: application/json' -H 'Accept: application/json' -d "{\"username\":\"$MOBILE\",\"password\":\"$PASS\",\"company_id\":$CID}")"
log "完成：$MOBILE / $PASS  → 企业「$CNAME」(id=$CID, 套餐 UNLIMITED)"
