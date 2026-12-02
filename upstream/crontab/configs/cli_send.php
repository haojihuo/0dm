<?php
/**
 * 到点发送：站内信（本仓 MQTT + 收件箱）与微信（newcube 客服/模板）。
 */

if (!function_exists('crontab_php_bin')) {
    require __DIR__ . '/cli_pdo.php';
}
if (!function_exists('crontab_cloud_auth')) {
    require __DIR__ . '/cli_cloud.php';
}
if (!function_exists('crontab_inbox_insert')) {
    require __DIR__ . '/cli_inbox.php';
}
if (!function_exists('crontab_weixin_send_company')) {
    require __DIR__ . '/cli_weixin.php';
}

function crontab_sendstyle_list($raw)
{
    if (is_array($raw)) {
        $parts = $raw;
    } else {
        $parts = explode(',', (string)$raw);
    }
    $list = [];
    foreach ($parts as $v) {
        $v = trim((string)$v);
        if ($v === '服务号' || $v === '微信服务号' || strcasecmp($v, 'weixin') === 0) {
            $v = '微信';
        }
        if ($v !== '' && !in_array($v, $list, true)) {
            $list[] = $v;
        }
    }
    return $list;
}

function crontab_task_inbox_meta(array $task, $cid, $adminid, $content, $viewCid = null)
{
    $cid = intval($cid);
    if ($viewCid === null) {
        $viewCid = $cid > 0 ? $cid : 0;
    } else {
        $viewCid = intval($viewCid);
    }
    $origin = $cid > 0 ? 'company' : 'platform';
    $grade = isset($task['sendgrade']) ? $task['sendgrade'] : (isset($task['level']) ? $task['level'] : '');
    $confirm = isset($task['confirm']) ? $task['confirm'] : '';
    $image = crontab_task_image_url($task);
    $types = isset($task['types']) ? (string)$task['types'] : 'system';
    if ($types === '' || $types === 'push' || $types === 'auto' || $types === 'form' || $types === 'data') {
        $types = 'system';
    }
    return [
        'taskmessage_id' => isset($task['id']) ? (string)$task['id'] : '',
        'adminid' => (string)$adminid,
        'title' => isset($task['title']) ? (string)$task['title'] : '',
        'content' => (string)$content,
        'type' => $types,
        'source' => $origin === 'platform' ? '平台推送' : '企业推送',
        'origin' => $origin,
        'level' => crontab_inbox_level($grade),
        'imageUrl' => $image,
        'actionUrl' => isset($task['sendurl']) ? (string)$task['sendurl'] : '',
        'needConfirm' => crontab_inbox_need_confirm($confirm),
        'cid' => $cid,
        'viewCid' => $viewCid,
    ];
}

/**
 * 先落库再 MQTT，payload.id = {cid}_{recordid}
 * @return array{ok: bool, id?: string, error?: string}
 */
function crontab_send_inbox_one(PDO $pdo, array $task, $cid, $adminid, $content, $viewCid = null, $existingRecordId = 0)
{
    $adminid = trim((string)$adminid);
    if ($adminid === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $adminid)) {
        return ['ok' => false, 'error' => 'invalid_adminid'];
    }
    $meta = crontab_task_inbox_meta($task, $cid, $adminid, $content, $viewCid);
    $existingRecordId = intval($existingRecordId);
    if ($existingRecordId > 0) {
        $recordid = $existingRecordId;
    } else {
        try {
            $recordid = crontab_inbox_insert($pdo, $meta);
        } catch (PDOException $e) {
            return ['ok' => false, 'phase' => 'insert_inbox', 'error' => $e->getMessage()];
        }
    }
    $publicId = crontab_inbox_public_id($cid, $recordid);
    $payload = [
        'id' => $publicId,
        'title' => $meta['title'],
        'content' => $meta['content'],
        'type' => $meta['type'],
        'source' => $meta['source'],
        'origin' => $meta['origin'],
        'level' => $meta['level'],
        'imageUrl' => $meta['imageUrl'],
        'needConfirm' => $meta['needConfirm'],
        'sendTime' => date('Y-m-d H:i:s'),
        'actionUrl' => $meta['actionUrl'],
        'cid' => intval($cid),
        'viewCid' => intval($meta['viewCid']),
        'taskMessageId' => $meta['taskmessage_id'],
        'read' => false,
        'confirmed' => false,
    ];
    $phpbin = crontab_php_bin();
    $publish = dirname(__DIR__) . '/mqtt/publish.php';
    $cmd = $phpbin . ' ' . escapeshellarg($publish) . ' '
        . escapeshellarg($meta['taskmessage_id']) . ' '
        . escapeshellarg((string)$cid) . ' '
        . escapeshellarg($adminid) . ' '
        . escapeshellarg(json_encode($payload, JSON_UNESCAPED_UNICODE)) . ' '
        . escapeshellarg('skip_db');
    $output = [];
    $code = 0;
    exec($cmd . ' 2>&1', $output, $code);
    if ($code !== 0) {
        return [
            'ok' => false,
            'id' => $publicId,
            'phase' => 'mqtt_publish',
            'error' => implode("\n", $output),
            'exit' => $code,
        ];
    }
    return ['ok' => true, 'id' => $publicId];
}

function crontab_send_weixin_enterprise($cid, array $task, array $userIds, $content, $authorization)
{
    $cid = intval($cid);
    if ($cid <= 0) {
        return ['ok' => true, 'skipped' => true, 'users' => [], 'outcomes' => [], 'failed_count' => 0, 'pending_count' => 0];
    }
    $roster = crontab_cloud_company_members($cid, $authorization);
    if (empty($roster['ok'])) {
        $err = $roster['error'] !== '' ? $roster['error'] : 'members_unavailable';
        $users = [];
        foreach ($userIds as $uid) {
            $uid = trim((string)$uid);
            if ($uid === '' || isset($users[$uid])) {
                continue;
            }
            $users[$uid] = ['status' => 'failed', 'error' => $err, 'openid' => '', 'push_id' => '', 'mode' => ''];
        }
        return [
            'ok' => false,
            'error' => $err,
            'users' => $users,
            'outcomes' => [],
            'results' => [],
            'failed_count' => count($users),
            'pending_count' => 0,
        ];
    }
    $map = crontab_weixin_openid_map($roster['items']);
    $storedIds = [];
    $storedOids = [];
    foreach (explode(',', isset($task['sendmanids']) ? (string)$task['sendmanids'] : '') as $uid) {
        $uid = trim($uid);
        if ($uid !== '') {
            $storedIds[] = $uid;
        }
    }
    foreach (explode(',', isset($task['sendmanopenids']) ? (string)$task['sendmanopenids'] : '') as $oid) {
        $oid = trim($oid);
        if ($oid !== '') {
            $storedOids[] = $oid;
        }
    }
    $storedMap = [];
    if (count($storedIds) === count($storedOids) && count($storedIds) > 0) {
        foreach ($storedIds as $i => $uid) {
            $storedMap[$uid] = $storedOids[$i];
        }
    }
    $users = [];
    $pairs = [];
    $seen = [];
    foreach ($userIds as $uid) {
        $uid = trim((string)$uid);
        if ($uid === '' || isset($seen[$uid])) {
            continue;
        }
        $seen[$uid] = true;
        $oid = isset($map[$uid]) ? $map[$uid] : '';
        if ($oid === '' && isset($storedMap[$uid])) {
            $oid = $storedMap[$uid];
        }
        if ($oid === '') {
            $users[$uid] = ['status' => 'skipped', 'error' => 'no_openid', 'openid' => '', 'push_id' => '', 'mode' => ''];
            continue;
        }
        $pairs[$uid] = $oid;
    }
    $title = isset($task['title']) ? (string)$task['title'] : '';
    $link = isset($task['sendurl']) ? (string)$task['sendurl'] : '';
    $image = crontab_task_image_url($task);
    if (empty($pairs)) {
        return [
            'ok' => true,
            'skipped' => true,
            'users' => $users,
            'outcomes' => [],
            'results' => [],
            'failed_count' => 0,
            'pending_count' => 0,
            'image_url' => $image,
        ];
    }
    $sent = crontab_weixin_send_company($cid, $authorization, $title, $content, array_values($pairs), $link, $image);
    $outcomes = isset($sent['outcomes']) && is_array($sent['outcomes']) ? $sent['outcomes'] : [];
    foreach ($pairs as $uid => $oid) {
        $st = isset($outcomes[$oid]) ? $outcomes[$oid] : ['status' => 'failed', 'error' => 'weixin_not_attempted', 'push_id' => '', 'mode' => ''];
        $users[$uid] = [
            'status' => $st['status'],
            'error' => $st['error'],
            'openid' => $oid,
            'push_id' => $st['push_id'],
            'mode' => $st['mode'],
        ];
    }
    $sent['users'] = $users;
    return $sent;
}
