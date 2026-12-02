#!/usr/bin/php
<?php
/**
 * 企业端站内信执行入口
 * cron：php sendcompanymessage.php {cid} {taskmessage_id} [job_id] 2>&1 | php addcrontabrecord.php …
 * 表单日期提醒（types=form）带 job_id，正文与接收人取自 taskmessagejob
 */
error_reporting(E_ALL & ~E_NOTICE);

require __DIR__ . '/configs/cli_pdo.php';
require __DIR__ . '/configs/cli_cloud.php';
require __DIR__ . '/configs/cli_filter.php';
require __DIR__ . '/configs/cli_form_validate.php';
require __DIR__ . '/configs/cli_send.php';
require __DIR__ . '/configs/cli_delivery.php';

$cid = isset($argv[1]) ? $argv[1] : '';
$taskmessage_id = isset($argv[2]) ? $argv[2] : '';
$jobid = (isset($argv[3]) && is_numeric($argv[3])) ? intval($argv[3]) : 0;
if (!is_numeric($cid) || !is_numeric($taskmessage_id)) {
    crontab_cli_feedback(false, 'invalid_params', [
        'usage' => 'sendcompanymessage.php {cid} {taskmessage_id} [job_id]',
        'hint' => 'cid 须 > 0；taskmessage_id 须为数字。表单日期提醒会带第 3 参 job_id。cron 由 updateCrontabFiles 生成，勿把 adminid 当作第 2 个参数',
    ]);
    exit(1);
}

try {
    $pdo = crontab_pdo($cid);
} catch (PDOException $e) {
    crontab_cli_feedback(false, 'pdo_exception', [
        'detail' => $e->getMessage(),
        'hint' => intval($cid) > 0
            ? ('检查 configs/db.php 的 company 连接及库 company_' . intval($cid))
            : '检查 configs/db.php 平台库 crontab 连接',
    ]);
    exit(1);
}

$stmt = $pdo->prepare("SELECT * FROM taskmessage WHERE id = :id AND status = '启用' AND isdel = '0'");
$stmt->execute([':id' => $taskmessage_id]);

$found = false;
$sent = 0;
$failed = 0;
$skipped = 0;
$wxFailed = 0;
$failDetails = [];

while ($arr = $stmt->fetch()) {
    $found = true;
    $job = null;
    if ($jobid > 0) {
        try {
            $jobStmt = $pdo->prepare('SELECT * FROM taskmessagejob WHERE job_id = :jid AND taskmessage_id = :tid LIMIT 1');
            $jobStmt->execute([':jid' => $jobid, ':tid' => $taskmessage_id]);
            $jobRow = $jobStmt->fetch();
            if (is_array($jobRow)) {
                $job = $jobRow;
                $jobStatus = isset($job['status']) ? $job['status'] : '';
                if ($jobStatus === 'sent' || $jobStatus === 'skip') {
                    crontab_cli_feedback(true, '', [
                        'cid' => $cid,
                        'taskid' => $taskmessage_id,
                        'job_id' => $jobid,
                        'status' => $jobStatus,
                        'hint' => $jobStatus === 'skip' ? '作业已作废，跳过' : '作业已发送，跳过',
                    ]);
                    exit(0);
                }
            } else {
                crontab_cli_feedback(false, 'job_not_found', [
                    'cid' => $cid,
                    'taskid' => $taskmessage_id,
                    'job_id' => $jobid,
                    'hint' => 'taskmessagejob 无此 job_id，或与 taskmessage_id 不匹配',
                ]);
                exit(1);
            }
        } catch (PDOException $e) {
            crontab_cli_feedback(false, 'pdo_exception', [
                'detail' => $e->getMessage(),
                'hint' => '读取 taskmessagejob 失败，检查企业库表是否已创建',
            ]);
            exit(1);
        }
    }
    $msgTypes = isset($arr['types']) ? $arr['types'] : '';
    if ($msgTypes === 'data') {
        crontab_cli_feedback(true, '', [
            'cid' => $cid,
            'taskid' => $taskmessage_id,
            'skipped' => true,
            'hint' => 'types=data 只在表单提交时由 Api.pushmessage 触发，定时调度不发送',
        ]);
        exit(0);
    }
    if ($msgTypes === 'form' && $jobid <= 0) {
        crontab_cli_feedback(false, 'job_required', [
            'cid' => $cid,
            'taskid' => $taskmessage_id,
            'hint' => 'types=form 须带 job_id：sendcompanymessage.php {cid} {taskid} {job_id}',
        ]);
        exit(1);
    }
    $auth = crontab_cloud_auth($cid);
    // 发送前兜底：关联表单/字段失效则停用并不发；校验服务不可用时也不得继续发
    $formCheck = crontab_validate_task_form_config($cid, $auth, $arr);
    if (empty($formCheck['ok'])) {
        $err = isset($formCheck['error']) ? $formCheck['error'] : 'form_invalid';
        $msg = isset($formCheck['message']) ? $formCheck['message'] : '表单配置无效';
        if ($err === 'form_deleted' || $err === 'field_deleted') {
            $disabled = ['ok' => false];
            try {
                $platform = crontab_pdo(0);
                $disabled = crontab_disable_company_form_task($pdo, $platform, $cid, $taskmessage_id, $msg . '，发送前自动停用');
                if (!empty($disabled['ok'])) {
                    crontab_refresh_crontab_files();
                }
            } catch (PDOException $e) {
                $disabled = ['ok' => false, 'detail' => $e->getMessage()];
            }
            crontab_cli_feedback(false, $err, [
                'cid' => $cid,
                'taskid' => $taskmessage_id,
                'job_id' => $jobid,
                'message' => $msg,
                'missing_fields' => isset($formCheck['missing_fields']) ? $formCheck['missing_fields'] : [],
                'disabled' => $disabled,
                'hint' => '配置失效，已停用任务且本轮不发送',
            ]);
            exit(0);
        }
        crontab_cli_feedback(false, 'form_check_unavailable', [
            'cid' => $cid,
            'taskid' => $taskmessage_id,
            'job_id' => $jobid,
            'message' => $msg,
            'hint' => '表单校验服务暂不可用，不得默认配置有效继续发送',
        ]);
        exit(1);
    }
    $content = ($job && isset($job['content']) && $job['content'] !== '')
        ? $job['content']
        : (isset($arr['content']) ? $arr['content'] : '');
    $adminids = [];
    $openids = [];
    if ($job && isset($job['sendmanids']) && $job['sendmanids'] !== '') {
        $adminids = crontab_parse_member_ids($job['sendmanids']);
    } else {
        $resolved = crontab_resolve_enterprise_recipients($cid, $arr, $auth);
        if (!empty($resolved['skip_send'])) {
            $reason = $resolved['note'] !== '' ? $resolved['note'] : '筛选未命中，本轮不发';
            $skip = crontab_enterprise_deliver(
                $pdo, $cid, $arr, [], '', $auth,
                $jobid > 0 ? 'form_date' : 'cron',
                $jobid > 0 ? ('job-' . $jobid) : ('run-' . date('YmdHi')),
                ($job && isset($job['instanceid'])) ? (string)$job['instanceid'] : '',
                ($job && isset($job['fire_at'])) ? (string)$job['fire_at'] : date('Y-m-d H:i:00'),
                null, 0, $reason
            );
            crontab_cli_feedback(true, '', [
                'cid' => $cid,
                'taskid' => $taskmessage_id,
                'job_id' => $jobid,
                'batch_id' => $skip['batch_id'],
                'sent' => 0,
                'skipped_filter' => true,
                'matched_instance_count' => $resolved['matched_instance_count'],
                'hint' => $reason,
            ]);
            exit(0);
        }
        $adminids = $resolved['user_ids'];
        $openids = $resolved['openids'];
        if (!empty($adminids)) {
            try {
                $upd = $pdo->prepare('UPDATE taskmessage SET sendmanids = :ids, sendmanopenids = :oids WHERE id = :id');
                $upd->execute([
                    ':ids' => implode(',', $adminids),
                    ':oids' => implode(',', $openids),
                    ':id' => $arr['id'],
                ]);
            } catch (PDOException $e) {
            }
        }
    }
    if (empty($adminids)) {
        $adminids = crontab_parse_member_ids(isset($arr['sendmanids']) ? $arr['sendmanids'] : '');
    }
    $sendstyle = crontab_sendstyle_list(isset($arr['sendstyle']) ? $arr['sendstyle'] : '');
    $delivery = crontab_enterprise_deliver(
        $pdo, $cid, $arr, $adminids, $content, $auth,
        $jobid > 0 ? 'form_date' : 'cron',
        $jobid > 0 ? ('job-' . $jobid) : ('run-' . date('YmdHi')),
        ($job && isset($job['instanceid'])) ? (string)$job['instanceid'] : '',
        ($job && isset($job['fire_at'])) ? (string)$job['fire_at'] : date('Y-m-d H:i:00'),
        $sendstyle
    );
    foreach ($delivery['recipients'] as $person) {
        $inboxStatus = isset($person['inbox']['status']) ? $person['inbox']['status'] : '';
        if ($inboxStatus === 'sent') {
            $sent++;
        } elseif ($inboxStatus === 'failed') {
            $failed++;
            if (count($failDetails) < 5) {
                $failDetails[] = ['adminid' => $person['adminid'], 'error' => $person['inbox']['error']];
            }
        } else {
            $skipped++;
        }
    }
    if (!empty($delivery['weixin']['failed_count'])) {
        $wxFailed++;
        if (count($failDetails) < 8) {
            $failDetails[] = ['channel' => 'weixin', 'detail' => $delivery['weixin']];
        }
    }
}

if (!$found) {
    crontab_cli_feedback(false, 'task_not_found', [
        'cid' => $cid,
        'taskid' => $taskmessage_id,
        'hint' => 'taskmessage 无匹配启用记录（status=启用且 isdel=0）。请确认已启用且 cid 对应库正确',
    ]);
    exit(0);
}

$ok = ($failed === 0 && $wxFailed === 0);
if ($ok && $jobid > 0 && $sent > 0) {
    try {
        $upd = $pdo->prepare("UPDATE taskmessagejob SET status = 'sent' WHERE job_id = :jid");
        $upd->execute([':jid' => $jobid]);
        $platform = crontab_pdo(0);
        if ($platform instanceof PDO) {
            crontab_consume_form_job($platform, $cid, $taskmessage_id, $jobid);
        }
    } catch (PDOException $e) {
    }
}
crontab_cli_feedback($ok, $ok ? '' : 'publish_failed', [
    'cid' => $cid,
    'taskid' => $taskmessage_id,
    'job_id' => $jobid,
    'sent' => $sent,
    'failed' => $failed,
    'weixin_failed' => $wxFailed,
    'skipped' => $skipped,
    'fail_details' => $failDetails,
    'hint' => $ok
        ? '站内信走 crontab MQTT 并写入收件箱；微信走 newcube 客服消息+模板消息'
        : '部分发布失败。站内信查 Broker；微信查 Token 与公众号配置',
]);
exit($ok ? 0 : 1);
