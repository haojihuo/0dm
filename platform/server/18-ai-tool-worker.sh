#!/usr/bin/env bash
# 18：AI 小工具「工作流」处理方式 —— ai-service 迁移（运行记录步骤表）+ 独立队列 ai-tools 的 worker（cron + flock）。
#     幂等，可反复跑（ai-service 代码更新后重跑即可：迁移、让两种 worker 换新代码）。
#     前置：本地 .\push-dir.ps1 -Local ai-service -Remote /opt/jdy2/ai-service -Exclude vendor,node_modules,.env,storage,dist,bootstrap/cache,.phpunit.result.cache
#     为什么单独一条队列：默认队列上是「生成系统」的长任务（一个任务几分钟到半小时，单 worker），
#     填表的人点「AI 处理」不能排在它后面等。这里默认起 2 个 worker（JDY2_AI_TOOL_WORKERS 可调，1～4）。
#     只写 /opt/jdy2/** 和 /etc/cron.d/jdy2-ai-tool-worker；不碰 php-fpm / nginx，不碰现网。
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
[[ "$(id -u)" == 0 ]] || die "要 root"
load_conf

AI_ROOT=$JDY2_ROOT/ai-service
AI_DB=${DB_PREFIX}newcube_ai
QUEUE=ai-tools
WORKERS=${JDY2_AI_TOOL_WORKERS:-2}
guard_path "$AI_ROOT"; guard_db "$AI_DB"
[[ -f "$AI_ROOT/artisan" ]] || die "缺 $AI_ROOT（先 push-dir）"
[[ "$WORKERS" =~ ^[1-4]$ ]] || die "JDY2_AI_TOOL_WORKERS 只能是 1～4，现在是 $WORKERS"

# ---- 1. 迁移 ----------------------------------------------------------------------
(cd "$AI_ROOT" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction --quiet 2>&1 | tail -1) || true
artisan "$AI_ROOT" optimize:clear >/dev/null
artisan "$AI_ROOT" migrate --force > "$JDY2_LOG/migrate-ai.log" 2>&1 || { tail -20 "$JDY2_LOG/migrate-ai.log"; die "ai migrate 失败"; }
log "migrate：$(grep -cE 'DONE' "$JDY2_LOG/migrate-ai.log" || true) 个已执行"
chown -R $RUN_USER:$RUN_GROUP "$AI_ROOT/storage" "$AI_ROOT/bootstrap/cache"
has_steps=$(mysql_jdy2 -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$AI_DB' AND table_name='ai_tool_run_steps'" || echo 0)
[[ "$has_steps" == 1 ]] || die "库 $AI_DB 里没有 ai_tool_run_steps 表（迁移没跑上？）"

# ---- 2. worker 脚本 + cron --------------------------------------------------------
# 一次运行最长 180 秒（config tools.workflow.max_seconds），任务自身超时 300 秒，worker 再留 30 秒收尾。
worker="$JDY2_BIN/ai-tool-worker.sh"; guard_path "$worker"
cat > "$worker" <<EOF
#!/usr/bin/env bash
# jdy2 AI 小工具（工作流方式）队列 worker：只吃队列 $QUEUE。由 /etc/cron.d/jdy2-ai-tool-worker 每分钟拉起；
# 参数是实例号，每个实例一把 flock 锁；--max-time 到点自退，下一分钟再起（顺带吃到新代码）。
n="\${1:-1}"
[[ "\$n" =~ ^[1-4]\$ ]] || exit 2
exec flock -n $JDY2_ROOT/run/ai-tool-worker-\$n.lock \\
  /usr/bin/php -d memory_limit=512M $AI_ROOT/artisan queue:work database --queue=$QUEUE --sleep=1 --tries=1 --timeout=330 --max-jobs=200 --max-time=3500 \\
  >> $JDY2_LOG/ai-tool-worker.log 2>&1
EOF
chmod 755 "$worker"

cron="/etc/cron.d/jdy2-ai-tool-worker"; guard_path "$cron"
{
  echo "# jdy2（5174）AI 小工具工作流队列（$QUEUE）worker —— 每分钟确保 $WORKERS 个在跑（flock 每实例一把锁）。由 18-ai-tool-worker.sh 生成，别手改。"
  echo "SHELL=/bin/bash"
  echo "PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
  for i in $(seq 1 "$WORKERS"); do echo "* * * * * $RUN_USER $worker $i"; done
} > "$cron"
chmod 644 "$cron"
install -d -o $RUN_USER -g $RUN_GROUP -m 755 "$JDY2_ROOT/run"
touch "$JDY2_LOG/ai-tool-worker.log"; chown $RUN_USER:$RUN_GROUP "$JDY2_LOG/ai-tool-worker.log"

# ---- 3. 让在跑的 worker 换新代码（两条队列的都换），再立刻拉起 ---------------------
# queue:restart 只是写一个时间戳，worker 跑完手上的任务后自己退出；用运行用户执行，缓存文件的属主才对。
runuser -u $RUN_USER -- /usr/bin/php "$AI_ROOT/artisan" queue:restart --no-interaction </dev/null | tail -1
sleep 3
for i in $(seq 1 "$WORKERS"); do
  setsid -f runuser -u $RUN_USER -- "$worker" "$i" </dev/null >/dev/null 2>&1 || true
done
[[ -x "$JDY2_BIN/ai-worker.sh" ]] && { setsid -f runuser -u $RUN_USER -- "$JDY2_BIN/ai-worker.sh" </dev/null >/dev/null 2>&1 || true; }
sleep 3

# ---- 4. 健康 ----------------------------------------------------------------------
# 只数 php 进程本身（flock 的命令行里也带着同一串参数）
tw=$(pgrep -u $RUN_USER -f "^/usr/bin/php .*$AI_ROOT/artisan queue:work database --queue=$QUEUE" | wc -l)
aw=$(pgrep -u $RUN_USER -f "^/usr/bin/php .*$AI_ROOT/artisan queue:work database --sleep=2" | wc -l)
log "worker：$QUEUE 队列 $tw 个（预期 $WORKERS），默认队列 $aw 个（手上有长任务时会等它跑完再换）"
log "队列积压：$QUEUE=$(mysql_jdy2 -N -e "SELECT COUNT(*) FROM $AI_DB.jobs WHERE queue='$QUEUE'" || echo '?') default=$(mysql_jdy2 -N -e "SELECT COUNT(*) FROM $AI_DB.jobs WHERE queue='default'" || echo '?')"
log "健康：/up=$(http_code "http://127.0.0.1:${JDY2_AI_PORT:-9213}/up") meta=$(http_code "http://127.0.0.1:${JDY2_AI_PORT:-9213}/api/v1/ai/meta")"
log "现网回归（只读）：gateway 8080 /up=$(http_code http://127.0.0.1:8080/up)  ai 9113 /up=$(http_code http://127.0.0.1:9113/up)"
(( tw >= 1 )) || die "$QUEUE 队列没有 worker 在跑，看 $JDY2_LOG/ai-tool-worker.log"
echo JDY2_18_DONE
