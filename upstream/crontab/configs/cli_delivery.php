<?php
/**
 * 平台推送投递快照：每次发送一个批次，逐人逐渠道一行。
 * 姓名、角色取发送当时的值，之后账号变化不回写。
 */

if (!function_exists('crontab_send_inbox_one')) {
    require __DIR__ . '/cli_send.php';
}

function crontab_delivery_ensure_table(PDO $pdo)
{
    static $done = [];
    $key = spl_object_hash($pdo);
    if (isset($done[$key])) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS taskmessagedelivery(
        `id` int(11) NOT NULL AUTO_INCREMENT COMMENT '自增ID',
        `batch_id` varchar(64) NOT NULL COMMENT '发送批次',
        `taskmessage_id` varchar(100) NOT NULL COMMENT '任务ID',
        `trigger_type` varchar(32) DEFAULT NULL COMMENT '触发方式(cron/push/package_expiry/package_grace)',
        `company_id` varchar(32) DEFAULT '0' COMMENT '目标企业ID',
        `user_id` varchar(100) DEFAULT '' COMMENT '平台用户ID(与auth/me、收件箱adminid同一口径)',
        `iam_user_id` varchar(100) DEFAULT '' COMMENT 'IAM用户ID',
        `user_name` varchar(255) DEFAULT '' COMMENT '发送时姓名',
        `role` varchar(64) DEFAULT '' COMMENT '发送时角色',
        `channel` varchar(32) DEFAULT '' COMMENT '渠道(站内信/微信/resolve)',
        `status` varchar(16) DEFAULT '' COMMENT 'sent/failed/skipped/pending',
        `error` text DEFAULT NULL COMMENT '失败或跳过原因',
        `inbox_recordid` int(11) DEFAULT NULL COMMENT '站内信记录ID',
        `sent_at` datetime DEFAULT NULL COMMENT '发送时间',
        PRIMARY KEY (`id`),
        KEY `task_batch` (`taskmessage_id`, `batch_id`),
        KEY `batch_id` (`batch_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $columns = [
        'weixin_push_id' => "ALTER TABLE taskmessagedelivery ADD COLUMN `weixin_push_id` varchar(64) DEFAULT NULL COMMENT '微信推送ID' AFTER `inbox_recordid`",
        'weixin_mode' => "ALTER TABLE taskmessagedelivery ADD COLUMN `weixin_mode` varchar(32) DEFAULT NULL COMMENT 'customer_service/template' AFTER `weixin_push_id`",
        'openid' => "ALTER TABLE taskmessagedelivery ADD COLUMN `openid` varchar(128) DEFAULT NULL COMMENT '接收人OpenID' AFTER `weixin_mode`",
        'event_key' => "ALTER TABLE taskmessagedelivery ADD COLUMN `event_key` varchar(160) DEFAULT NULL COMMENT '触发事件' AFTER `batch_id`",
        'instance_id' => "ALTER TABLE taskmessagedelivery ADD COLUMN `instance_id` varchar(64) DEFAULT NULL COMMENT '表单数据ID' AFTER `trigger_type`",
        'execute_at' => "ALTER TABLE taskmessagedelivery ADD COLUMN `execute_at` datetime DEFAULT NULL COMMENT '本次执行或到期时间' AFTER `instance_id`",
    ];
    foreach ($columns as $name => $sql) {
        $exists = $pdo->query('SHOW COLUMNS FROM taskmessagedelivery LIKE ' . $pdo->quote($name));
        if ($exists && !$exists->fetch()) {
            $pdo->exec($sql);
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS taskmessageevent(
        `event_key` varchar(160) NOT NULL COMMENT '触发事件',
        `batch_id` varchar(64) NOT NULL COMMENT '发送批次',
        `taskmessage_id` varchar(100) NOT NULL COMMENT '任务ID',
        `trigger_type` varchar(32) DEFAULT NULL,
        `instance_id` varchar(64) DEFAULT NULL,
        `execute_at` datetime DEFAULT NULL,
        `opened_at` datetime DEFAULT NULL,
        PRIMARY KEY (`event_key`),
        KEY `batch_id` (`batch_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done[$key] = true;
}

function crontab_delivery_new_batch_id()
{
    return date('YmdHis') . '-' . bin2hex(random_bytes(4));
}

function crontab_delivery_write(PDO $pdo, array $rows)
{
    if (empty($rows)) {
        return;
    }
    crontab_delivery_ensure_table($pdo);
    $stmt = $pdo->prepare('INSERT INTO taskmessagedelivery SET
        batch_id = :batch_id, event_key = :event_key, taskmessage_id = :tid, trigger_type = :trigger_type,
        instance_id = :instance_id, execute_at = :execute_at,
        company_id = :company_id, user_id = :user_id, iam_user_id = :iam_user_id,
        user_name = :user_name, role = :role, channel = :channel, status = :status,
        error = :error, inbox_recordid = :inbox_recordid, weixin_push_id = :weixin_push_id,
        weixin_mode = :weixin_mode, openid = :openid, sent_at = :sent_at');
    foreach ($rows as $r) {
        $stmt->execute([
            ':batch_id' => $r['batch_id'],
            ':event_key' => isset($r['event_key']) ? (string)$r['event_key'] : '',
            ':tid' => (string)$r['taskmessage_id'],
            ':trigger_type' => (string)$r['trigger'],
            ':instance_id' => isset($r['instance_id']) ? (string)$r['instance_id'] : '',
            ':execute_at' => !empty($r['execute_at']) ? $r['execute_at'] : null,
            ':company_id' => (string)intval($r['company_id']),
            ':user_id' => (string)$r['user_id'],
            ':iam_user_id' => (string)$r['iam_user_id'],
            ':user_name' => (string)$r['user_name'],
            ':role' => (string)$r['role'],
            ':channel' => (string)$r['channel'],
            ':status' => (string)$r['status'],
            ':error' => (string)$r['error'],
            ':inbox_recordid' => $r['inbox_recordid'] === null ? null : intval($r['inbox_recordid']),
            ':weixin_push_id' => isset($r['weixin_push_id']) ? (string)$r['weixin_push_id'] : '',
            ':weixin_mode' => isset($r['weixin_mode']) ? (string)$r['weixin_mode'] : '',
            ':openid' => isset($r['openid']) ? (string)$r['openid'] : '',
            ':sent_at' => $r['sent_at'],
        ]);
    }
}

/**
 * 把请求里显式给出的平台用户 ID 包装成目标（没有选人规则的测试发送）。
 */
function crontab_delivery_targets_from_ids(array $userIds, $companyId = 0)
{
    $out = [];
    $seen = [];
    foreach ($userIds as $uid) {
        $uid = trim((string)$uid);
        if ($uid === '' || isset($seen[$uid])) {
            continue;
        }
        $seen[$uid] = true;
        $hit = [
            'company_id' => intval($companyId),
            'iam_user_id' => '',
            'name' => '',
            'role' => '',
            'openid' => '',
        ];
        $out[] = $hit + ['user_id' => $uid, 'companies' => [$hit]];
    }
    return $out;
}

/** 解析阶段让某家企业不产生目标的错误（名册不可信），不含 skipped / warning。 */
function crontab_resolve_failed_errors(array $errors)
{
    $out = [];
    foreach ($errors as $err) {
        if (!isset($err['status']) || $err['status'] === 'failed') {
            $out[] = $err;
        }
    }
    return $out;
}

/** 目标的全部命中企业；老结构没有 companies 时退回单企业。 */
function crontab_target_companies(array $t)
{
    if (!empty($t['companies']) && is_array($t['companies'])) {
        return array_values($t['companies']);
    }
    return [[
        'company_id' => intval($t['company_id']),
        'iam_user_id' => isset($t['iam_user_id']) ? $t['iam_user_id'] : '',
        'name' => isset($t['name']) ? $t['name'] : '',
        'role' => isset($t['role']) ? $t['role'] : '',
        'openid' => isset($t['openid']) ? $t['openid'] : '',
    ]];
}

/**
 * 按同一批目标投递站内信 / 微信，并写入快照。
 * 每人每渠道只发一次；快照按命中企业各写一行，同一人同一渠道的多行共享 inbox_recordid 和结果。
 * $resolveErrors 记为 channel=resolve 的行：failed 名册不可信，skipped 没有人符合角色，warning 仅提示（记 skipped）。
 * 成功后把 taskmessage.sendmanids / sendmanopenids 回写为本批成功投递的去重名单。
 * @return array
 */
function crontab_platform_deliver(PDO $pdo, array $task, array $targets, $content, $trigger, $authorization = '', array $resolveErrors = [], $sendstyle = null)
{
    $taskId = isset($task['id']) ? (string)$task['id'] : '';
    $batchId = crontab_delivery_new_batch_id();
    $now = date('Y-m-d H:i:s');
    if ($sendstyle === null) {
        $sendstyle = crontab_sendstyle_list(isset($task['sendstyle']) ? $task['sendstyle'] : '');
    }
    if (empty($sendstyle)) {
        $sendstyle = ['站内信'];
    }
    $rows = [];
    $row = function ($companyId, $userId, array $hit, $channel, $status, $error, $recordid, array $wx = []) use ($batchId, $taskId, $trigger, $now) {
        return [
            'batch_id' => $batchId,
            'taskmessage_id' => $taskId,
            'trigger' => $trigger,
            'company_id' => $companyId,
            'user_id' => $userId,
            'iam_user_id' => isset($hit['iam_user_id']) ? $hit['iam_user_id'] : '',
            'user_name' => isset($hit['name']) ? $hit['name'] : '',
            'role' => isset($hit['role']) ? $hit['role'] : '',
            'channel' => $channel,
            'status' => $status,
            'error' => $error,
            'inbox_recordid' => $recordid,
            'weixin_push_id' => isset($wx['push_id']) ? (string)$wx['push_id'] : '',
            'weixin_mode' => isset($wx['mode']) ? (string)$wx['mode'] : '',
            'openid' => isset($wx['openid']) ? (string)$wx['openid'] : '',
            'sent_at' => $now,
        ];
    };
    $perCompany = function (array $t, $channel, $status, $error, $recordid, array $wx = []) use ($row) {
        $out = [];
        foreach (crontab_target_companies($t) as $hit) {
            $out[] = $row(intval($hit['company_id']), $t['user_id'], $hit, $channel, $status, $error, $recordid, $wx);
        }
        return $out;
    };
    foreach ($resolveErrors as $err) {
        $status = (isset($err['status']) && $err['status'] !== 'failed') ? 'skipped' : 'failed';
        $rows[] = $row(isset($err['company_id']) ? intval($err['company_id']) : 0, '', [], 'resolve', $status,
            isset($err['error']) ? (string)$err['error'] : 'resolve_failed', null);
    }

    $inboxIds = [];
    $inboxFails = [];
    if (in_array('站内信', $sendstyle, true)) {
        foreach ($targets as $t) {
            $companies = crontab_target_companies($t);
            $viewCid = count($companies) === 1 ? intval($companies[0]['company_id']) : 0;
            $one = crontab_send_inbox_one($pdo, $task, 0, $t['user_id'], $content, $viewCid);
            $recordid = null;
            if (isset($one['id']) && preg_match('/_(\d+)$/', (string)$one['id'], $m)) {
                $recordid = intval($m[1]);
            }
            if (!empty($one['ok'])) {
                $inboxIds[] = isset($one['id']) ? $one['id'] : '';
                $rows = array_merge($rows, $perCompany($t, '站内信', 'sent', '', $recordid));
            } else {
                $error = isset($one['error']) ? (string)$one['error'] : 'publish_failed';
                $inboxFails[] = [
                    'company_ids' => array_map(function ($c) { return intval($c['company_id']); }, $companies),
                    'adminid' => $t['user_id'],
                    'phase' => isset($one['phase']) ? $one['phase'] : 'insert_inbox',
                    'error' => $error,
                ];
                $rows = array_merge($rows, $perCompany($t, '站内信', 'failed', $error, $recordid));
            }
        }
    }

    $weixin = null;
    if (in_array('微信', $sendstyle, true)) {
        $weixin = crontab_platform_deliver_weixin($task, $targets, $content, $authorization);
        foreach ($targets as $t) {
            $st = isset($weixin['users'][$t['user_id']]) ? $weixin['users'][$t['user_id']] : ['status' => 'failed', 'error' => 'weixin_not_attempted', 'openid' => '', 'push_id' => '', 'mode' => ''];
            $rows = array_merge($rows, $perCompany($t, '微信', $st['status'], $st['error'], null, $st));
        }
    }

    try {
        crontab_delivery_write($pdo, $rows);
    } catch (PDOException $e) {
    }

    $successUsers = [];
    $successOpenids = [];
    $byStatus = ['sent' => [], 'failed' => [], 'skipped' => [], 'pending' => []];
    foreach ($rows as $r) {
        $key = $r['channel'] === 'resolve'
            ? ('resolve|' . $r['company_id'] . '|' . $r['error'])
            : ($r['user_id'] . '|' . $r['channel']);
        $status = isset($byStatus[$r['status']]) ? $r['status'] : 'skipped';
        $byStatus[$status][$key] = true;
        if ($status === 'sent') {
            $successUsers[$r['user_id']] = true;
        }
    }
    $sent = count($byStatus['sent']);
    $failed = count($byStatus['failed']);
    $skipped = count($byStatus['skipped']);
    $pending = count($byStatus['pending']);
    if (is_array($weixin)) {
        foreach ($weixin['users'] as $uid => $st) {
            if ($st['status'] === 'sent' && !empty($st['openid'])) {
                $successOpenids[$st['openid']] = true;
            }
        }
    }
    if (!empty($successUsers) && $taskId !== '') {
        try {
            $upd = $pdo->prepare('UPDATE taskmessage SET sendmanids = :ids, sendmanopenids = :oids WHERE id = :id');
            $upd->execute([
                ':ids' => implode(',', array_keys($successUsers)),
                ':oids' => implode(',', array_keys($successOpenids)),
                ':id' => $taskId,
            ]);
        } catch (PDOException $e) {
        }
    }

    $targetCompanies = [];
    foreach ($targets as $t) {
        foreach (crontab_target_companies($t) as $hit) {
            if (intval($hit['company_id']) > 0) {
                $targetCompanies[intval($hit['company_id'])] = true;
            }
        }
    }
    $failedCompanies = [];
    foreach (crontab_resolve_failed_errors($resolveErrors) as $err) {
        $failedCompanies[] = ['company_id' => intval($err['company_id']), 'error' => (string)$err['error']];
    }

    return [
        'batch_id' => $batchId,
        'targets' => count($targets),
        'target_companies' => count($targetCompanies),
        'sent' => $sent,
        'failed' => $failed,
        'skipped' => $skipped,
        'pending' => $pending,
        'success_users' => count($successUsers),
        'failed_companies' => $failedCompanies,
        'resolve_errors' => $resolveErrors,
        'inbox' => in_array('站内信', $sendstyle, true)
            ? ['ok' => empty($inboxFails), 'ids' => $inboxIds, 'errors' => $inboxFails]
            : null,
        'weixin' => $weixin,
    ];
}

/**
 * 微信每人只发一次：按命中企业顺序找到第一家有 openid 的企业，用该企业的公众号发送。
 * 找不到 openid 的人记为 skipped。users 以 user_id 为键。
 * @return array{ok: bool, results: array, users: array}
 */
function crontab_platform_deliver_weixin(array $task, array $targets, $content, $authorization)
{
    $title = isset($task['title']) ? (string)$task['title'] : '';
    $link = isset($task['sendurl']) ? (string)$task['sendurl'] : '';
    $image = crontab_task_image_url($task);
    $auths = [];
    $maps = [];
    $authFor = function ($companyId) use (&$auths, $authorization) {
        if (!isset($auths[$companyId])) {
            $a = crontab_cloud_auth($companyId);
            $auths[$companyId] = $a !== '' ? $a : (string)$authorization;
        }
        return $auths[$companyId];
    };
    $users = [];
    $groups = [];
    foreach ($targets as $t) {
        $chosen = 0;
        $oid = '';
        foreach (crontab_target_companies($t) as $hit) {
            $companyId = intval($hit['company_id']);
            if ($companyId <= 0) {
                continue;
            }
            $oid = isset($hit['openid']) ? (string)$hit['openid'] : '';
            if ($oid === '') {
                if (!isset($maps[$companyId])) {
                    $auth = $authFor($companyId);
                    $maps[$companyId] = $auth !== '' ? crontab_weixin_openid_map(crontab_cloud_getmembers($companyId, $auth)) : [];
                }
                $oid = isset($maps[$companyId][$t['user_id']]) ? $maps[$companyId][$t['user_id']] : '';
            }
            if ($oid !== '') {
                $chosen = $companyId;
                break;
            }
        }
        if ($chosen === 0) {
            $users[$t['user_id']] = ['status' => 'skipped', 'error' => 'no_openid', 'openid' => ''];
            continue;
        }
        $groups[$chosen][$t['user_id']] = $oid;
    }
    $results = [];
    foreach ($groups as $companyId => $owners) {
        $auth = $authFor($companyId);
            if ($auth === '') {
            foreach ($owners as $uid => $oid) {
                $users[$uid] = ['status' => 'failed', 'error' => 'weixin_auth_missing', 'openid' => $oid, 'push_id' => '', 'mode' => ''];
            }
            continue;
        }
        $one = crontab_weixin_send_company($companyId, $auth, $title, $content, array_values($owners), $link, $image);
        $one['company_id'] = $companyId;
        $results[] = $one;
        $outcomes = isset($one['outcomes']) && is_array($one['outcomes']) ? $one['outcomes'] : [];
        foreach ($owners as $uid => $oid) {
            $st = isset($outcomes[$oid]) ? $outcomes[$oid] : ['status' => 'failed', 'error' => 'weixin_not_attempted', 'push_id' => '', 'mode' => ''];
            $users[$uid] = [
                'status' => $st['status'],
                'error' => $st['error'],
                'openid' => $oid,
                'push_id' => $st['push_id'],
                'mode' => $st['mode'],
            ];
        }
    }
    $failed = 0;
    $pending = 0;
    foreach ($users as $st) {
        if ($st['status'] === 'failed') {
            $failed++;
        } elseif ($st['status'] === 'pending') {
            $pending++;
        }
    }
    return [
        'ok' => ($failed === 0 && $pending === 0),
        'pending' => $pending > 0,
        'failed_count' => $failed,
        'pending_count' => $pending,
        'results' => $results,
        'users' => $users,
        'image_url' => $image,
    ];
}

/**
 * 任务 ID 条件：可传单个 ID，也可传自动消息规则历次保存的全部 ID。
 * @return array{0: string, 1: array}
 */
function crontab_delivery_task_in($taskIds)
{
    $ids = [];
    foreach ((array)$taskIds as $id) {
        $id = (string)intval($id);
        if ($id !== '0' && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    if (empty($ids)) {
        $ids = ['0'];
    }
    return [implode(',', array_fill(0, count($ids), '?')), $ids];
}

/**
 * 某任务的投递快照（新批次在前）。
 * @return array
 */
function crontab_delivery_rows(PDO $pdo, $taskIds)
{
    crontab_delivery_ensure_table($pdo);
    list($in, $params) = crontab_delivery_task_in($taskIds);
    $stmt = $pdo->prepare('SELECT * FROM taskmessagedelivery WHERE taskmessage_id IN (' . $in . ') ORDER BY sent_at DESC, id ASC');
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * 发送记录详情：快照逐人逐渠道 + 站内信已读状态；快照上线前的旧站内信记录标 snapshot=false。
 * @return array{items: array, summary: array}
 */
/**
 * 打开发送详情前，用微信推送 ID 拉取 result_detail，把仍为 pending 的行改成实际成功或失败。
 */
function crontab_weixin_refresh_pending(PDO $pdo, $taskIds = null)
{
    crontab_delivery_ensure_table($pdo);
    $sql = "SELECT id, company_id, openid, weixin_push_id FROM taskmessagedelivery
        WHERE channel = '微信' AND status = 'pending' AND weixin_push_id IS NOT NULL AND weixin_push_id <> ''";
    $params = [];
    if ($taskIds !== null) {
        list($in, $params) = crontab_delivery_task_in($taskIds);
        $sql .= ' AND taskmessage_id IN (' . $in . ')';
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $groups = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $key = intval($r['company_id']) . '|' . (string)$r['weixin_push_id'];
        $groups[$key][] = $r;
    }
    if (empty($groups)) {
        return;
    }
    $upd = $pdo->prepare("UPDATE taskmessagedelivery SET status = :status, error = :error WHERE id = :id AND status = 'pending'");
    foreach ($groups as $list) {
        $companyId = intval($list[0]['company_id']);
        $pushId = (string)$list[0]['weixin_push_id'];
        $auth = crontab_cloud_auth($companyId);
        if ($auth === '') {
            continue;
        }
        $fetched = crontab_weixin_fetch_push($companyId, $auth, $pushId);
        if (empty($fetched['ok']) || empty($fetched['payload']) || !is_array($fetched['payload'])) {
            continue;
        }
        $openids = [];
        foreach ($list as $r) {
            if ((string)$r['openid'] !== '') {
                $openids[] = (string)$r['openid'];
            }
        }
        $outcomes = crontab_weixin_outcomes_from_payload($openids, '', $pushId, $fetched['payload']);
        foreach ($list as $r) {
            $oid = (string)$r['openid'];
            if ($oid === '' || !isset($outcomes[$oid]) || $outcomes[$oid]['status'] === 'pending') {
                continue;
            }
            $upd->execute([
                ':status' => $outcomes[$oid]['status'],
                ':error' => $outcomes[$oid]['status'] === 'sent' ? '' : (string)$outcomes[$oid]['error'],
                ':id' => intval($r['id']),
            ]);
        }
    }
}

/**
 * 同一触发事件只对应一个 batch_id。已有事件直接复用，重试不新开批次。
 * @return array{batch_id: string, event_key: string, reused: bool}
 */
function crontab_delivery_claim_event(PDO $pdo, $taskId, $eventKey, $trigger, $instanceId = '', $executeAt = '')
{
    crontab_delivery_ensure_table($pdo);
    $eventKey = substr((string)$eventKey, 0, 160);
    if ($eventKey === '') {
        $eventKey = 'gen:' . crontab_delivery_new_batch_id();
    }
    $find = $pdo->prepare('SELECT batch_id FROM taskmessageevent WHERE event_key = :k LIMIT 1');
    $find->execute([':k' => $eventKey]);
    $row = $find->fetch(PDO::FETCH_ASSOC);
    if (is_array($row) && $row['batch_id'] !== '') {
        return ['batch_id' => (string)$row['batch_id'], 'event_key' => $eventKey, 'reused' => true];
    }
    $batchId = crontab_delivery_new_batch_id();
    $ins = $pdo->prepare('INSERT INTO taskmessageevent
        (event_key, batch_id, taskmessage_id, trigger_type, instance_id, execute_at, opened_at)
        VALUES (:k, :b, :tid, :trigger, :instance, :execute_at, :opened)');
    try {
        $ins->execute([
            ':k' => $eventKey,
            ':b' => $batchId,
            ':tid' => (string)$taskId,
            ':trigger' => (string)$trigger,
            ':instance' => (string)$instanceId,
            ':execute_at' => $executeAt !== '' ? $executeAt : null,
            ':opened' => date('Y-m-d H:i:s'),
        ]);
    } catch (PDOException $e) {
        $find->execute([':k' => $eventKey]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && $row['batch_id'] !== '') {
            return ['batch_id' => (string)$row['batch_id'], 'event_key' => $eventKey, 'reused' => true];
        }
        throw $e;
    }
    return ['batch_id' => $batchId, 'event_key' => $eventKey, 'reused' => false];
}

/**
 * 没有显式事件 ID 时，同一任务、同一正文在 120 秒内的逐人调用和重试并入当前批。
 * 正文不同就是另一批，即使发生在同一分钟。超过 120 秒的再次提交是新批。
 */
function crontab_delivery_fallback_event_key(PDO $pdo, $taskId, $content)
{
    crontab_delivery_ensure_table($pdo);
    $hash = substr(hash('sha256', (string)$taskId . "\n" . (string)$content), 0, 20);
    $prefix = 'fb:' . intval($taskId) . ':' . $hash . ':';
    $stmt = $pdo->prepare('SELECT event_key, opened_at FROM taskmessageevent WHERE event_key LIKE :p ORDER BY opened_at DESC LIMIT 1');
    $stmt->execute([':p' => $prefix . '%']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $gen = 1;
    if (is_array($row) && isset($row['event_key'])) {
        $gen = intval(substr((string)$row['event_key'], strlen($prefix)));
        if ($gen < 1) {
            $gen = 1;
        }
        $opened = strtotime((string)$row['opened_at']);
        if ($opened !== false && (time() - $opened) <= 120 && (time() - $opened) >= 0) {
            return $prefix . $gen;
        }
        $gen++;
    }
    return $prefix . $gen;
}

function crontab_delivery_event_key(PDO $pdo, $taskId, $explicit, $instanceId, $executeAt, $content)
{
    $explicit = trim((string)$explicit);
    if ($explicit !== '') {
        $safe = preg_replace('/[^A-Za-z0-9_.:-]/', '', $explicit);
        if ($safe === '') {
            $safe = substr(hash('sha256', $explicit), 0, 20);
        }
        return 'evt:' . intval($taskId) . ':' . substr($safe, 0, 80);
    }
    $instanceId = trim((string)$instanceId);
    $executeAt = trim((string)$executeAt);
    if ($instanceId !== '' && $executeAt !== '') {
        $instanceId = substr(preg_replace('/[^A-Za-z0-9_.:#-]/', '', $instanceId), 0, 40);
        $executeAt = substr(preg_replace('/[^0-9: -]/', '', $executeAt), 0, 19);
        return 'form:' . intval($taskId) . ':' . $instanceId . ':' . $executeAt;
    }
    return crontab_delivery_fallback_event_key($pdo, $taskId, $content);
}

function crontab_delivery_find_channel(PDO $pdo, $batchId, $userId, $channel)
{
    crontab_delivery_ensure_table($pdo);
    $stmt = $pdo->prepare('SELECT * FROM taskmessagedelivery WHERE batch_id = :b AND user_id = :u AND channel = :c ORDER BY id ASC LIMIT 1');
    $stmt->execute([
        ':b' => (string)$batchId,
        ':u' => (string)$userId,
        ':c' => (string)$channel,
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function crontab_delivery_put(PDO $pdo, array $r)
{
    $existing = crontab_delivery_find_channel($pdo, $r['batch_id'], $r['user_id'], $r['channel']);
    if ($existing === null) {
        crontab_delivery_write($pdo, [$r]);
        return;
    }
    $stmt = $pdo->prepare('UPDATE taskmessagedelivery SET
        status = :status, error = :error, inbox_recordid = :inbox_recordid,
        weixin_push_id = :weixin_push_id, weixin_mode = :weixin_mode, openid = :openid,
        event_key = :event_key, instance_id = :instance_id, execute_at = :execute_at, trigger_type = :trigger
        WHERE id = :id');
    $stmt->execute([
        ':status' => (string)$r['status'],
        ':error' => (string)$r['error'],
        ':inbox_recordid' => $r['inbox_recordid'] === null ? null : intval($r['inbox_recordid']),
        ':weixin_push_id' => isset($r['weixin_push_id']) ? (string)$r['weixin_push_id'] : '',
        ':weixin_mode' => isset($r['weixin_mode']) ? (string)$r['weixin_mode'] : '',
        ':openid' => isset($r['openid']) ? (string)$r['openid'] : '',
        ':event_key' => isset($r['event_key']) ? (string)$r['event_key'] : '',
        ':instance_id' => isset($r['instance_id']) ? (string)$r['instance_id'] : '',
        ':execute_at' => !empty($r['execute_at']) ? $r['execute_at'] : null,
        ':trigger' => (string)$r['trigger'],
        ':id' => intval($existing['id']),
    ]);
}

function crontab_delivery_task_all(PDO $pdo, $taskId)
{
    crontab_weixin_refresh_pending($pdo, $taskId);
    crontab_delivery_ensure_table($pdo);
    $stmt = $pdo->prepare('SELECT * FROM taskmessagedelivery WHERE taskmessage_id = :tid ORDER BY sent_at ASC, id ASC');
    $stmt->execute([':tid' => (string)$taskId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * 企业任务一次触发的全部接收人、全部渠道共用一个 batch_id。
 * 已成功或已受理的渠道不重发；失败重试更新原行。
 */
function crontab_enterprise_deliver(PDO $pdo, $cid, array $task, array $userIds, $content, $authorization, $trigger, $eventKey, $instanceId = '', $executeAt = '', $sendstyle = null, $recipientTotal = 0, $skipReason = '')
{
    $cid = intval($cid);
    $taskId = isset($task['id']) ? (string)$task['id'] : '';
    $claimed = crontab_delivery_claim_event($pdo, $taskId, $eventKey, $trigger, $instanceId, $executeAt);
    $batchId = $claimed['batch_id'];
    $now = date('Y-m-d H:i:s');
    if ($sendstyle === null) {
        $sendstyle = crontab_sendstyle_list(isset($task['sendstyle']) ? $task['sendstyle'] : '');
    }
    if (empty($sendstyle)) {
        $sendstyle = ['站内信'];
    }
    $wantInbox = in_array('站内信', $sendstyle, true);
    $wantWx = in_array('微信', $sendstyle, true);
    $ids = [];
    $seen = [];
    foreach ($userIds as $uid) {
        $uid = trim((string)$uid);
        if ($uid === '' || isset($seen[$uid])) {
            continue;
        }
        $seen[$uid] = true;
        $ids[] = $uid;
    }
    $base = [
        'batch_id' => $batchId,
        'event_key' => $claimed['event_key'],
        'taskmessage_id' => $taskId,
        'trigger' => (string)$trigger,
        'instance_id' => (string)$instanceId,
        'execute_at' => (string)$executeAt,
        'company_id' => $cid,
        'iam_user_id' => '',
        'user_name' => '',
        'role' => '',
        'sent_at' => $now,
    ];
    $note = function ($error) use ($pdo, $base) {
        crontab_delivery_put($pdo, $base + [
            'user_id' => '',
            'channel' => 'resolve',
            'status' => 'skipped',
            'error' => (string)$error,
            'inbox_recordid' => null,
            'weixin_push_id' => '',
            'weixin_mode' => '',
            'openid' => '',
        ]);
    };
    if ($skipReason !== '') {
        $note($skipReason);
    } elseif (empty($ids)) {
        $note('recipients_empty');
    }
    $recipientTotal = intval($recipientTotal);
    if ($recipientTotal > count($ids)) {
        crontab_delivery_put($pdo, $base + [
            'user_id' => '__notice',
            'channel' => 'resolve',
            'status' => 'skipped',
            'error' => 'recipient_truncated:delivered=' . count($ids) . ',total=' . $recipientTotal,
            'inbox_recordid' => null,
            'weixin_push_id' => '',
            'weixin_mode' => '',
            'openid' => '',
        ]);
    }
    $inboxUsers = [];
    $inboxIds = [];
    $inboxFails = [];
    if ($wantInbox) {
        foreach ($ids as $uid) {
            $prev = crontab_delivery_find_channel($pdo, $batchId, $uid, '站内信');
            if (is_array($prev) && $prev['status'] === 'sent' && !empty($prev['inbox_recordid'])) {
                $inboxUsers[$uid] = ['status' => 'sent', 'recordid' => intval($prev['inbox_recordid']), 'error' => ''];
                $inboxIds[] = intval($prev['inbox_recordid']);
                continue;
            }
            $existingId = (is_array($prev) && !empty($prev['inbox_recordid'])) ? intval($prev['inbox_recordid']) : 0;
            $one = crontab_send_inbox_one($pdo, $task, $cid, $uid, $content, null, $existingId);
            $recordid = $existingId;
            if (!empty($one['id']) && preg_match('/_(\d+)$/', (string)$one['id'], $m)) {
                $recordid = intval($m[1]);
            }
            $ok = !empty($one['ok']);
            $err = $ok ? '' : (isset($one['error']) ? (string)$one['error'] : 'publish_failed');
            $inboxUsers[$uid] = ['status' => $ok ? 'sent' : 'failed', 'recordid' => $recordid > 0 ? $recordid : null, 'error' => $err];
            if ($ok && $recordid > 0) {
                $inboxIds[] = $recordid;
            } else {
                $inboxFails[] = ['adminid' => $uid, 'error' => $err, 'phase' => isset($one['phase']) ? $one['phase'] : 'insert_inbox'];
            }
            crontab_delivery_put($pdo, $base + [
                'user_id' => $uid,
                'channel' => '站内信',
                'status' => $ok ? 'sent' : 'failed',
                'error' => $err,
                'inbox_recordid' => $recordid > 0 ? $recordid : null,
                'weixin_push_id' => '',
                'weixin_mode' => '',
                'openid' => '',
                'sent_at' => (is_array($prev) && !empty($prev['sent_at'])) ? $prev['sent_at'] : $now,
            ]);
        }
    }
    $wx = ['ok' => true, 'skipped' => !$wantWx, 'users' => [], 'failed_count' => 0, 'pending_count' => 0, 'sent_count' => 0, 'state' => $wantWx ? 'skipped' : 'skipped'];
    if ($wantWx && !empty($ids)) {
        $todo = [];
        foreach ($ids as $uid) {
            $prev = crontab_delivery_find_channel($pdo, $batchId, $uid, '微信');
            if (is_array($prev) && ($prev['status'] === 'sent' || $prev['status'] === 'pending')) {
                $wx['users'][$uid] = [
                    'status' => (string)$prev['status'],
                    'error' => (string)$prev['error'],
                    'openid' => (string)$prev['openid'],
                    'push_id' => (string)$prev['weixin_push_id'],
                    'mode' => (string)$prev['weixin_mode'],
                ];
                continue;
            }
            $todo[] = $uid;
        }
        if (!empty($todo)) {
            $sent = crontab_send_weixin_enterprise($cid, $task, $todo, $content, $authorization);
            $users = isset($sent['users']) && is_array($sent['users']) ? $sent['users'] : [];
            foreach ($todo as $uid) {
                $st = isset($users[$uid]) ? $users[$uid] : ['status' => 'failed', 'error' => 'weixin_not_attempted', 'openid' => '', 'push_id' => '', 'mode' => ''];
                $wx['users'][$uid] = $st;
                $prev = crontab_delivery_find_channel($pdo, $batchId, $uid, '微信');
                crontab_delivery_put($pdo, $base + [
                    'user_id' => $uid,
                    'channel' => '微信',
                    'status' => isset($st['status']) ? (string)$st['status'] : 'failed',
                    'error' => isset($st['error']) ? (string)$st['error'] : '',
                    'inbox_recordid' => null,
                    'weixin_push_id' => isset($st['push_id']) ? (string)$st['push_id'] : '',
                    'weixin_mode' => isset($st['mode']) ? (string)$st['mode'] : '',
                    'openid' => isset($st['openid']) ? (string)$st['openid'] : '',
                    'sent_at' => (is_array($prev) && !empty($prev['sent_at'])) ? $prev['sent_at'] : $now,
                ]);
            }
        }
        $failed = 0;
        $pending = 0;
        $sentCount = 0;
        foreach ($wx['users'] as $st) {
            if ($st['status'] === 'failed') {
                $failed++;
            } elseif ($st['status'] === 'pending') {
                $pending++;
            } elseif ($st['status'] === 'sent') {
                $sentCount++;
            }
        }
        $wx['failed_count'] = $failed;
        $wx['pending_count'] = $pending;
        $wx['sent_count'] = $sentCount;
        $wx['state'] = crontab_weixin_channel_state($wx);
        $wx['ok'] = ($failed === 0 && $pending === 0 && $sentCount > 0);
    }
    $recipients = [];
    foreach ($ids as $uid) {
        $recipients[] = [
            'adminid' => $uid,
            'inbox' => isset($inboxUsers[$uid]) ? $inboxUsers[$uid] : ['status' => 'skipped', 'recordid' => null, 'error' => ''],
            'weixin' => isset($wx['users'][$uid]) ? $wx['users'][$uid] : ['status' => 'skipped', 'error' => '', 'push_id' => '', 'mode' => '', 'openid' => ''],
        ];
    }
    return [
        'batch_id' => $batchId,
        'event_key' => $claimed['event_key'],
        'reused' => $claimed['reused'],
        'trigger' => (string)$trigger,
        'instance_id' => (string)$instanceId,
        'execute_at' => (string)$executeAt,
        'inbox' => ['ok' => empty($inboxFails), 'ids' => $inboxIds, 'errors' => $inboxFails, 'users' => $inboxUsers],
        'weixin' => $wx,
        'recipients' => $recipients,
    ];
}

/**
 * 企业任务的服务号投递：写入本企业库快照。受理记 pending，不记 sent。
 */
function crontab_enterprise_record_weixin(PDO $pdo, $cid, array $task, array $userIds, $content, $authorization, $trigger = 'cron')
{
    $cid = intval($cid);
    $wx = crontab_send_weixin_enterprise($cid, $task, $userIds, $content, $authorization);
    $batchId = crontab_delivery_new_batch_id();
    $now = date('Y-m-d H:i:s');
    $taskId = isset($task['id']) ? (string)$task['id'] : '';
    $rows = [];
    $users = isset($wx['users']) && is_array($wx['users']) ? $wx['users'] : [];
    foreach ($users as $uid => $st) {
        $rows[] = [
            'batch_id' => $batchId,
            'taskmessage_id' => $taskId,
            'trigger' => $trigger,
            'company_id' => $cid,
            'user_id' => (string)$uid,
            'iam_user_id' => '',
            'user_name' => '',
            'role' => '',
            'channel' => '微信',
            'status' => isset($st['status']) ? (string)$st['status'] : 'failed',
            'error' => isset($st['error']) ? (string)$st['error'] : '',
            'inbox_recordid' => null,
            'weixin_push_id' => isset($st['push_id']) ? (string)$st['push_id'] : '',
            'weixin_mode' => isset($st['mode']) ? (string)$st['mode'] : '',
            'openid' => isset($st['openid']) ? (string)$st['openid'] : '',
            'sent_at' => $now,
        ];
    }
    try {
        crontab_delivery_write($pdo, $rows);
    } catch (PDOException $e) {
    }
    $wx['batch_id'] = $batchId;
    return $wx;
}

function crontab_weixin_task_rows(PDO $pdo, $taskId)
{
    crontab_weixin_refresh_pending($pdo, $taskId);
    crontab_delivery_ensure_table($pdo);
    $stmt = $pdo->prepare("SELECT * FROM taskmessagedelivery WHERE taskmessage_id = :tid AND channel = '微信' ORDER BY sent_at DESC, id ASC");
    $stmt->execute([':tid' => (string)$taskId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function crontab_delivery_detail(PDO $pdo, $taskIds)
{
    crontab_weixin_refresh_pending($pdo, $taskIds);
    crontab_inbox_ensure_columns($pdo);
    $rows = crontab_delivery_rows($pdo, $taskIds);
    list($in, $params) = crontab_delivery_task_in($taskIds);
    $stmt = $pdo->prepare("SELECT recordid, taskmessage_id, adminid, viewcid, used, usedtime, confirmend, confirmendtime, timer
        FROM taskmessagesendrecord
        WHERE taskmessage_id IN (" . $in . ") AND (isdel = '0' OR isdel IS NULL OR isdel = 0)
        ORDER BY timer DESC, recordid DESC");
    $stmt->execute($params);
    $inbox = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $inbox[intval($r['recordid'])] = $r;
    }
    $items = [];
    $linked = [];
    foreach ($rows as $r) {
        $rid = ($r['inbox_recordid'] !== null && $r['inbox_recordid'] !== '') ? intval($r['inbox_recordid']) : 0;
        $rec = ($rid > 0 && isset($inbox[$rid])) ? $inbox[$rid] : null;
        if ($rid > 0) {
            $linked[$rid] = true;
        }
        $items[] = [
            'snapshot' => true,
            'taskmessage_id' => (string)$r['taskmessage_id'],
            'batch_id' => $r['batch_id'],
            'trigger' => $r['trigger_type'],
            'sent_at' => $r['sent_at'],
            'company_id' => intval($r['company_id']),
            'user_id' => (string)$r['user_id'],
            'iam_user_id' => (string)$r['iam_user_id'],
            'user_name' => (string)$r['user_name'],
            'role' => (string)$r['role'],
            'channel' => (string)$r['channel'],
            'status' => (string)$r['status'],
            'error' => (string)$r['error'],
            'weixin_push_id' => isset($r['weixin_push_id']) ? (string)$r['weixin_push_id'] : '',
            'weixin_mode' => isset($r['weixin_mode']) ? (string)$r['weixin_mode'] : '',
            'openid' => isset($r['openid']) ? (string)$r['openid'] : '',
            'status_label' => ($r['channel'] === '微信') ? crontab_weixin_status_label($r['status']) : (string)$r['status'],
            'recordid' => $rid > 0 ? $rid : null,
            'used' => $rec !== null ? (string)$rec['used'] : null,
            'usedtime' => $rec !== null ? $rec['usedtime'] : null,
            'confirmend' => $rec !== null ? (string)$rec['confirmend'] : null,
            'confirmendtime' => $rec !== null ? $rec['confirmendtime'] : null,
        ];
    }
    foreach ($inbox as $rid => $rec) {
        if (isset($linked[$rid])) {
            continue;
        }
        $view = intval($rec['viewcid']);
        $items[] = [
            'snapshot' => false,
            'taskmessage_id' => (string)$rec['taskmessage_id'],
            'batch_id' => null,
            'trigger' => null,
            'sent_at' => $rec['timer'],
            'company_id' => $view > 0 ? $view : null,
            'user_id' => (string)$rec['adminid'],
            'iam_user_id' => null,
            'user_name' => null,
            'role' => null,
            'channel' => '站内信',
            'status' => 'sent',
            'error' => '',
            'recordid' => $rid,
            'used' => (string)$rec['used'],
            'usedtime' => $rec['usedtime'],
            'confirmend' => (string)$rec['confirmend'],
            'confirmendtime' => $rec['confirmendtime'],
        ];
    }
    return ['items' => $items, 'summary' => crontab_delivery_summary($items)];
}

/**
 * 明细所属批次。快照行用 batch_id；快照上线前的旧记录按「发送分钟 + 可见企业」归为历史批次 legacy-{YmdHi}-{viewcid}。
 */
function crontab_delivery_item_batch($it)
{
    if (!empty($it['batch_id'])) {
        return (string)$it['batch_id'];
    }
    $ts = strtotime((string)$it['sent_at']);
    return 'legacy-' . ($ts !== false ? date('YmdHi', $ts) : '000000000000') . '-' . intval($it['company_id']);
}

function crontab_delivery_filter_batch(array $items, $batchId)
{
    $batchId = (string)$batchId;
    return array_values(array_filter($items, function ($it) use ($batchId) {
        return crontab_delivery_item_batch($it) === $batchId;
    }));
}

function crontab_delivery_trigger_label($trigger)
{
    $labels = [
        'cron' => '到点发送',
        'push' => '即时推送',
        'data_submit' => '新数据提交',
        'form_date' => '表单日期提醒',
        'package_expiry' => '套餐到期提醒',
        'package_grace' => '套餐宽限提醒',
        'legacy' => '历史记录',
    ];
    return isset($labels[$trigger]) ? $labels[$trigger] : (string)$trigger;
}

/**
 * 某任务（含自动消息规则）的发送批次，新批次在前。
 * 每批带可读的发送时间、触发方式、目标企业和与 messagesendrecorddetail 同口径的统计。
 * @return array
 */
function crontab_delivery_batches(PDO $pdo, $taskIds)
{
    $detail = crontab_delivery_detail($pdo, $taskIds);
    $groups = [];
    foreach ($detail['items'] as $it) {
        $groups[crontab_delivery_item_batch($it)][] = $it;
    }
    $out = [];
    foreach ($groups as $batchId => $items) {
        $snapshot = !empty($items[0]['snapshot']);
        $trigger = $snapshot ? (string)$items[0]['trigger'] : 'legacy';
        $sentAt = '';
        $companies = [];
        foreach ($items as $it) {
            if ((string)$it['sent_at'] > $sentAt) {
                $sentAt = (string)$it['sent_at'];
            }
            if ($it['channel'] !== 'resolve' && !empty($it['company_id'])) {
                $companies[intval($it['company_id'])] = true;
            }
        }
        $ts = strtotime($sentAt);
        $s = crontab_delivery_summary($items);
        $out[] = [
            'batch_id' => $batchId,
            'taskmessage_id' => isset($items[0]['taskmessage_id']) ? (string)$items[0]['taskmessage_id'] : '',
            'snapshot' => $snapshot,
            'trigger' => $trigger,
            'trigger_label' => crontab_delivery_trigger_label($trigger),
            'sent_at' => $ts !== false ? date('Y-m-d H:i:s', $ts) : $sentAt,
            'company_ids' => array_keys($companies),
            'success_users' => $s['success_users'],
            'success_deliveries' => $s['success_deliveries'],
            'failed' => $s['failed'],
            'skipped' => $s['skipped'],
            'read' => $s['read'],
            'unread' => $s['unread'],
            'failed_companies' => $s['failed_companies'],
        ];
    }
    usort($out, function ($a, $b) {
        return strcmp($b['sent_at'], $a['sent_at']) ?: strcmp($b['batch_id'], $a['batch_id']);
    });
    return $out;
}

/**
 * 统计口径：一人命中多家企业时快照有多行，但只算一次投递。
 * 成功、失败、跳过按「批次 + 用户 + 渠道」去重；企业名册失败按「批次 + 企业 + 原因」去重；
 * 已读、未读按去重后的站内信 recordid 计算。
 */
function crontab_delivery_summary(array $items)
{
    $batches = [];
    $users = [];
    $byStatus = ['sent' => [], 'failed' => [], 'skipped' => [], 'pending' => []];
    $records = [];
    $companies = [];
    $failedCompanies = [];
    $legacy = 0;
    foreach ($items as $it) {
        $batch = !empty($it['batch_id']) ? (string)$it['batch_id'] : 'legacy';
        if ($batch !== 'legacy') {
            $batches[$batch] = true;
        }
        if (empty($it['snapshot'])) {
            $legacy++;
        }
        $isResolve = ($it['channel'] === 'resolve');
        $key = $isResolve
            ? ($batch . '|resolve|' . $it['company_id'] . '|' . $it['error'])
            : ($batch . '|' . $it['user_id'] . '|' . $it['channel'] . '|' . ($it['recordid'] !== null ? $it['recordid'] : ''));
        $status = isset($byStatus[$it['status']]) ? $it['status'] : 'skipped';
        $byStatus[$status][$key] = true;
        if ($isResolve) {
            if ($status === 'failed') {
                $failedCompanies[$batch . '|' . $it['company_id'] . '|' . $it['error']] = [
                    'batch_id' => $it['batch_id'],
                    'company_id' => intval($it['company_id']),
                    'error' => (string)$it['error'],
                ];
            }
            continue;
        }
        if (!empty($it['company_id'])) {
            $companies[intval($it['company_id'])] = true;
        }
        if ($status === 'sent') {
            if ($it['user_id'] !== '') {
                $users[$it['user_id']] = true;
            }
            if ($it['channel'] === '站内信' && $it['used'] !== null && $it['recordid'] !== null) {
                $records[$it['recordid']] = ((string)$it['used'] === '1');
            }
        }
    }
    $read = count(array_filter($records));
    return [
        'batches' => count($batches),
        'success_users' => count($users),
        'success_deliveries' => count($byStatus['sent']),
        'sent' => count($byStatus['sent']),
        'failed' => count($byStatus['failed']),
        'skipped' => count($byStatus['skipped']),
        'pending' => count($byStatus['pending']),
        'read' => $read,
        'unread' => count($records) - $read,
        'target_companies' => count($companies),
        'failed_companies' => array_values($failedCompanies),
        'legacy_records' => $legacy,
    ];
}

/**
 * 按人合并明细：每人一项，带全部命中企业（发送时的姓名、角色）和逐次投递结果。名册失败行不在此列，见 summary.failed_companies。
 */
function crontab_delivery_group_by_user(array $items)
{
    $out = [];
    foreach ($items as $it) {
        if ($it['channel'] === 'resolve' || $it['user_id'] === '') {
            continue;
        }
        $uid = $it['user_id'];
        if (!isset($out[$uid])) {
            $out[$uid] = [
                'user_id' => $uid,
                'iam_user_id' => $it['iam_user_id'],
                'user_name' => $it['user_name'],
                'snapshot' => !empty($it['snapshot']),
                'companies' => [],
                'deliveries' => [],
            ];
        }
        if ($it['company_id'] !== null && !isset($out[$uid]['companies'][$it['company_id']])) {
            $out[$uid]['companies'][$it['company_id']] = [
                'company_id' => $it['company_id'],
                'user_name' => $it['user_name'],
                'role' => $it['role'],
            ];
        }
        $dk = (string)$it['batch_id'] . '|' . $it['channel'] . '|' . ($it['recordid'] !== null ? $it['recordid'] : '');
        if (!isset($out[$uid]['deliveries'][$dk])) {
            $out[$uid]['deliveries'][$dk] = [
                'batch_id' => $it['batch_id'],
                'trigger' => $it['trigger'],
                'sent_at' => $it['sent_at'],
                'channel' => $it['channel'],
                'status' => $it['status'],
                'error' => $it['error'],
                'status_label' => isset($it['status_label']) ? $it['status_label'] : $it['status'],
                'weixin_push_id' => isset($it['weixin_push_id']) ? $it['weixin_push_id'] : '',
                'weixin_mode' => isset($it['weixin_mode']) ? $it['weixin_mode'] : '',
                'openid' => isset($it['openid']) ? $it['openid'] : '',
                'recordid' => $it['recordid'],
                'used' => $it['used'],
                'confirmend' => $it['confirmend'],
            ];
        }
    }
    foreach ($out as $uid => $u) {
        $out[$uid]['companies'] = array_values($u['companies']);
        $out[$uid]['deliveries'] = array_values($u['deliveries']);
    }
    return array_values($out);
}

/**
 * 最近一个批次的实际名单与成功、失败数。success_users 按人列出，companies 为全部命中企业。没有快照时返回 null。
 */
function crontab_delivery_last_batch(PDO $pdo, $taskIds)
{
    crontab_delivery_ensure_table($pdo);
    list($in, $params) = crontab_delivery_task_in($taskIds);
    $stmt = $pdo->prepare('SELECT batch_id, MAX(sent_at) sent_at FROM taskmessagedelivery WHERE taskmessage_id IN (' . $in . ') GROUP BY batch_id ORDER BY sent_at DESC, batch_id DESC LIMIT 1');
    $stmt->execute($params);
    $head = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$head) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM taskmessagedelivery WHERE batch_id = :bid ORDER BY id ASC');
    $stmt->execute([':bid' => $head['batch_id']]);
    $items = [];
    $trigger = '';
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $trigger = (string)$r['trigger_type'];
        $items[] = [
            'snapshot' => true,
            'batch_id' => $r['batch_id'],
            'trigger' => $r['trigger_type'],
            'sent_at' => $r['sent_at'],
            'company_id' => intval($r['company_id']),
            'user_id' => (string)$r['user_id'],
            'iam_user_id' => (string)$r['iam_user_id'],
            'user_name' => (string)$r['user_name'],
            'role' => (string)$r['role'],
            'channel' => (string)$r['channel'],
            'status' => (string)$r['status'],
            'error' => (string)$r['error'],
            'recordid' => ($r['inbox_recordid'] !== null && $r['inbox_recordid'] !== '') ? intval($r['inbox_recordid']) : null,
            'used' => null,
            'confirmend' => null,
        ];
    }
    $summary = crontab_delivery_summary($items);
    $success = [];
    foreach (crontab_delivery_group_by_user($items) as $u) {
        $ok = false;
        foreach ($u['deliveries'] as $d) {
            if ($d['status'] === 'sent') {
                $ok = true;
                break;
            }
        }
        if ($ok) {
            $success[] = [
                'user_id' => $u['user_id'],
                'iam_user_id' => $u['iam_user_id'],
                'user_name' => $u['user_name'],
                'companies' => $u['companies'],
            ];
        }
    }
    return [
        'batch_id' => $head['batch_id'],
        'trigger' => $trigger,
        'sent_at' => $head['sent_at'],
        'success_users' => $success,
        'success_count' => count($success),
        'failed_count' => $summary['failed'],
        'skipped_count' => $summary['skipped'],
        'target_companies' => $summary['target_companies'],
        'failed_companies' => $summary['failed_companies'],
    ];
}
