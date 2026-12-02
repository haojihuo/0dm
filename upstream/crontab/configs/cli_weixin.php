<?php
/**
 * 调云微信公众号推送：客服消息（48h 内）+ 模板消息（超时/未互动）。
 * POST https://mp.jdyclouds.com/api/v1/weixin/pushes
 */

if (!function_exists('crontab_cloud_auth')) {
    require __DIR__ . '/cli_cloud.php';
}

/**
 * 图片必须是微信服务器能拉取的绝对地址。相对路径补成 crontab 站点 URL。
 */
function crontab_public_asset_url($image)
{
    $image = trim((string)$image);
    if ($image === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $image)) {
        $image = 'https://crontab.jdyclouds.com/' . ltrim($image, '/');
    }
    return crontab_collapse_url_dots($image);
}

/** 去掉路径里的 . 和 ..，避免把 ../upload 拼成公网地址。 */
function crontab_collapse_url_dots($url)
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return $url;
    }
    $segs = explode('/', isset($parts['path']) ? $parts['path'] : '');
    $out = [];
    foreach ($segs as $seg) {
        if ($seg === '' || $seg === '.') {
            if ($seg === '' && empty($out)) {
                $out[] = '';
            }
            continue;
        }
        if ($seg === '..') {
            if (count($out) > 1) {
                array_pop($out);
            }
            continue;
        }
        $out[] = $seg;
    }
    $path = implode('/', $out);
    if ($path === '' || $path[0] !== '/') {
        $path = '/' . $path;
    }
    $rebuilt = $parts['scheme'] . '://' . $parts['host'] . $path;
    if (!empty($parts['query'])) {
        $rebuilt .= '?' . $parts['query'];
    }
    return $rebuilt;
}

/** 任务上的配图：image / imageUrl / image_url / imageUr1，并转成公网地址。 */
function crontab_task_image_url(array $task)
{
    foreach (['image', 'imageUrl', 'image_url', 'imageUr1'] as $key) {
        if (isset($task[$key]) && trim((string)$task[$key]) !== '') {
            return crontab_public_asset_url($task[$key]);
        }
    }
    return '';
}

function crontab_weixin_status_label($status)
{
    $map = [
        'pending' => '待发送',
        'sent' => '已发送',
        'failed' => '发送失败',
        'skipped' => '未发送',
    ];
    $status = (string)$status;
    return isset($map[$status]) ? $map[$status] : $status;
}

/**
 * 微信回执状态。没有逐 OpenID 的成功回执时保持 pending，不把「已受理」当成已发送。
 */
function crontab_weixin_normalize_status($raw)
{
    $s = trim((string)$raw);
    $low = strtolower($s);
    $pending = ['pending', 'queued', 'accepted', 'created', 'processing', 'waiting', '待发送', '处理中', '发送中', '已受理'];
    $sent = ['success', 'sent', 'ok', 'done', 'delivered', '成功', '已发送', '发送成功'];
    $failed = ['failed', 'fail', 'error', '失败', '发送失败'];
    if ($s === '') {
        return '';
    }
    if (in_array($s, $pending, true) || in_array($low, $pending, true)) {
        return 'pending';
    }
    if (in_array($s, $sent, true) || in_array($low, $sent, true)) {
        return 'sent';
    }
    if (in_array($s, $failed, true) || in_array($low, $failed, true)) {
        return 'failed';
    }
    return 'pending';
}

function crontab_weixin_unwrap($data)
{
    if (!is_array($data)) {
        return [];
    }
    if (isset($data['data']) && is_array($data['data'])) {
        $inner = $data['data'];
        foreach (['id', 'push_id', 'status', 'result_detail', 'results'] as $key) {
            if (array_key_exists($key, $inner)) {
                return $inner;
            }
        }
    }
    return $data;
}

function crontab_weixin_push_id(array $payload)
{
    foreach (['id', 'push_id', 'weixin_push_id'] as $key) {
        if (isset($payload[$key]) && $payload[$key] !== '' && $payload[$key] !== null) {
            return (string)$payload[$key];
        }
    }
    return '';
}

function crontab_weixin_detail_rows(array $payload)
{
    foreach (['result_detail', 'results', 'details', 'items'] as $key) {
        if (isset($payload[$key]) && is_array($payload[$key]) && !empty($payload[$key])) {
            return $payload[$key];
        }
    }
    return [];
}

function crontab_weixin_detail_error(array $row)
{
    foreach (['error', 'errmsg', 'reason', 'message', 'fail_reason', 'err_msg'] as $key) {
        if (isset($row[$key]) && trim((string)$row[$key]) !== '') {
            return trim((string)$row[$key]);
        }
    }
    return '';
}

/**
 * 把创建/查询响应落成 openid → 结果。没有该 openid 的 result_detail 时为 pending。
 * @return array<string, array{status: string, error: string, push_id: string, mode: string}>
 */
function crontab_weixin_outcomes_from_payload(array $openids, $mode, $pushId, array $payload, $fallbackStatus = 'pending', $fallbackError = '')
{
    $indexed = [];
    $rows = crontab_weixin_detail_rows($payload);
    $isList = $rows === [] || array_keys($rows) === range(0, count($rows) - 1);
    if ($isList) {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $oid = '';
            foreach (['openid', 'target_openid', 'to_user'] as $key) {
                if (!empty($row[$key])) {
                    $oid = trim((string)$row[$key]);
                    break;
                }
            }
            if ($oid !== '') {
                $indexed[$oid] = $row;
            }
        }
    } else {
        foreach ($rows as $oid => $row) {
            if (is_array($row)) {
                $indexed[trim((string)$oid)] = $row;
            }
        }
    }
    $top = crontab_weixin_normalize_status(isset($payload['status']) ? $payload['status'] : '');
    $out = [];
    foreach ($openids as $oid) {
        $oid = trim((string)$oid);
        if ($oid === '') {
            continue;
        }
        if (isset($indexed[$oid])) {
            $row = $indexed[$oid];
            $raw = '';
            foreach (['status', 'result', 'send_status', 'state'] as $key) {
                if (isset($row[$key]) && trim((string)$row[$key]) !== '') {
                    $raw = $row[$key];
                    break;
                }
            }
            $err = crontab_weixin_detail_error($row);
            $st = crontab_weixin_normalize_status($raw);
            if ($st === '' && array_key_exists('ok', $row)) {
                $flag = $row['ok'];
                if ($flag === true || $flag === 1 || $flag === '1' || $flag === 'true') {
                    $st = 'sent';
                } elseif ($flag === false || $flag === 0 || $flag === '0' || $flag === 'false') {
                    $st = 'failed';
                }
            }
            if ($st === '') {
                $st = $err !== '' ? 'failed' : 'pending';
            }
            if ($st === 'failed' && $err === '') {
                $err = '微信发送失败';
            }
            $out[$oid] = ['status' => $st, 'error' => $st === 'sent' ? '' : $err, 'push_id' => $pushId, 'mode' => (string)$mode];
            continue;
        }
        $st = $fallbackStatus;
        $err = $fallbackError;
        if ($top === 'failed') {
            $st = 'failed';
            if ($err === '') {
                $err = crontab_weixin_detail_error($payload);
                if ($err === '') {
                    $err = '微信发送失败';
                }
            }
        } elseif ($st !== 'failed') {
            $st = 'pending';
            $err = '';
        }
        $out[$oid] = ['status' => $st, 'error' => $err, 'push_id' => $pushId, 'mode' => (string)$mode];
    }
    return $out;
}

function crontab_weixin_failed_outcomes(array $openids, $mode, $error)
{
    $out = [];
    foreach ($openids as $oid) {
        $oid = trim((string)$oid);
        if ($oid === '') {
            continue;
        }
        $out[$oid] = ['status' => 'failed', 'error' => (string)$error, 'push_id' => '', 'mode' => (string)$mode];
    }
    return $out;
}

/**
 * 按 openid 拆成客服消息 / 模板消息两组。
 * @return array{customer_service: string[], template: string[]}
 */
function crontab_weixin_split_modes($companyId, array $openids, $authorization)
{
    $openids = array_values(array_unique(array_filter(array_map('trim', $openids))));
    $out = ['customer_service' => [], 'template' => []];
    if (empty($openids)) {
        return $out;
    }
    $info = crontab_cloud_curlget(
        'https://mp.jdyclouds.com/api/v1/weixin/push-recipients?limit=500',
        $authorization,
        $companyId
    );
    $within = [];
    if ($info['code'] == 1 && is_array($info['data'])) {
        $items = [];
        if (isset($info['data']['items']) && is_array($info['data']['items'])) {
            $items = $info['data']['items'];
        }
        foreach ($items as $row) {
            if (!is_array($row) || empty($row['openid'])) {
                continue;
            }
            $oid = trim((string)$row['openid']);
            if (!empty($row['within_48h'])) {
                $within[$oid] = true;
            }
        }
    }
    foreach ($openids as $oid) {
        if (isset($within[$oid])) {
            $out['customer_service'][] = $oid;
        } else {
            $out['template'][] = $oid;
        }
    }
    return $out;
}

function crontab_weixin_post_push($companyId, $authorization, $mode, $title, $content, array $openids, $linkUrl = '', $imageUrl = '')
{
    $openids = array_values(array_unique(array_filter(array_map('trim', $openids))));
    if (empty($openids)) {
        return ['ok' => true, 'skipped' => true, 'mode' => $mode, 'outcomes' => []];
    }
    $imageUrl = crontab_public_asset_url($imageUrl);
    // 模板消息不带图片。有图时不能改走模板并假装成功。
    if ($mode === 'template' && $imageUrl !== '') {
        return [
            'ok' => false,
            'mode' => $mode,
            'count' => count($openids),
            'error' => 'image_unsupported',
            'message' => '不支持图文',
            'outcomes' => crontab_weixin_failed_outcomes($openids, $mode, '不支持图文'),
        ];
    }
    $body = [
        'push_mode' => $mode,
        'title' => (string)$title,
        'content' => (string)$content,
        'target_openids' => $openids,
    ];
    if ($linkUrl !== '') {
        $body['link_url'] = $linkUrl;
    }
    if ($imageUrl !== '') {
        $body['image_url'] = $imageUrl;
    }
    $info = crontab_cloud_curlpost(
        'https://mp.jdyclouds.com/api/v1/weixin/pushes',
        $authorization,
        $companyId,
        $body
    );
    if ($info['code'] != 1 || !is_array($info['data'])) {
        $err = 'weixin_http_' . $info['code'];
        return [
            'ok' => false,
            'mode' => $mode,
            'count' => count($openids),
            'http' => $info['code'],
            'error' => $err,
            'data' => $info['data'],
            'request' => ['title' => (string)$title, 'has_image_url' => $imageUrl !== '', 'openid_count' => count($openids)],
            'outcomes' => crontab_weixin_failed_outcomes($openids, $mode, $err),
        ];
    }
    $payload = crontab_weixin_unwrap($info['data']);
    $pushId = crontab_weixin_push_id($payload);
    $outcomes = crontab_weixin_outcomes_from_payload($openids, $mode, $pushId, $payload);
    $failed = 0;
    $pending = 0;
    foreach ($outcomes as $one) {
        if ($one['status'] === 'failed') {
            $failed++;
        } elseif ($one['status'] === 'pending') {
            $pending++;
        }
    }
    return [
        'ok' => ($failed === 0 && $pending === 0),
        'pending' => $pending > 0,
        'mode' => $mode,
        'count' => count($openids),
        'http' => $info['code'],
        'push_id' => $pushId,
        'data' => $info['data'],
        'request' => ['title' => (string)$title, 'has_image_url' => $imageUrl !== '', 'openid_count' => count($openids)],
        'outcomes' => $outcomes,
    ];
}

function crontab_weixin_fetch_push($companyId, $authorization, $pushId)
{
    $pushId = trim((string)$pushId);
    if ($pushId === '' || $authorization === '') {
        return ['ok' => false, 'error' => 'weixin_auth_missing'];
    }
    // GET /api/v1/weixin/pushes/{id} 只允许 PUT/DELETE，返回 405。回执在列表的 result_detail 里。
    $seen = [];
    for ($page = 1; $page <= 8; $page++) {
        $info = crontab_cloud_curlget(
            'https://mp.jdyclouds.com/api/v1/weixin/pushes?limit=50&page=' . $page,
            $authorization,
            $companyId
        );
        if ($info['code'] != 1 || !is_array($info['data'])) {
            return ['ok' => false, 'http' => $info['code'], 'data' => $info['data']];
        }
        $payload = $info['data'];
        $items = [];
        if (isset($payload['items']) && is_array($payload['items'])) {
            $items = $payload['items'];
        } elseif (isset($payload['data']['items']) && is_array($payload['data']['items'])) {
            $items = $payload['data']['items'];
        }
        $fresh = 0;
        foreach ($items as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $rid = (string)$row['id'];
            if (isset($seen[$rid])) {
                continue;
            }
            $seen[$rid] = true;
            $fresh++;
            if ($rid === $pushId) {
                return ['ok' => true, 'payload' => $row];
            }
        }
        if ($fresh === 0 || count($items) < 50) {
            break;
        }
    }
    return ['ok' => false, 'error' => 'weixin_push_not_found', 'http' => 404];
}

/**
 * 一次发送的服务号汇总。pending 是已受理、待回执，不是发送失败。
 * @return string pending|sent|failed|partial|skipped
 */
function crontab_weixin_channel_state(array $wx)
{
    $counts = ['sent' => 0, 'pending' => 0, 'failed' => 0, 'skipped' => 0];
    if (!empty($wx['users']) && is_array($wx['users'])) {
        foreach ($wx['users'] as $st) {
            if (!is_array($st)) {
                continue;
            }
            $s = isset($st['status']) ? (string)$st['status'] : 'failed';
            if (!isset($counts[$s])) {
                $s = 'failed';
            }
            $counts[$s]++;
        }
    } else {
        $counts['failed'] = isset($wx['failed_count']) ? intval($wx['failed_count']) : 0;
        $counts['pending'] = isset($wx['pending_count']) ? intval($wx['pending_count']) : 0;
        $counts['sent'] = isset($wx['sent_count']) ? intval($wx['sent_count']) : 0;
    }
    $active = $counts['sent'] + $counts['pending'] + $counts['failed'];
    if ($active === 0) {
        return 'skipped';
    }
    if ($counts['failed'] > 0 && $counts['sent'] === 0 && $counts['pending'] === 0) {
        return 'failed';
    }
    if ($counts['failed'] > 0) {
        return 'partial';
    }
    if ($counts['pending'] > 0) {
        return 'pending';
    }
    return 'sent';
}

/**
 * 向一家企业的一批 openid 推送。
 * 48 小时内走客服图文（带 image_url）；超出窗口且带图片时不发模板，逐人记「不支持图文」。
 * 创建接口返回待发送，outcomes 为 pending，直到 result_detail 确认。
 * @return array{ok: bool, results: array, outcomes: array, error?: string}
 */
function crontab_weixin_send_company($companyId, $authorization, $title, $content, array $openids, $linkUrl = '', $imageUrl = '')
{
    $companyId = intval($companyId);
    $imageUrl = crontab_public_asset_url($imageUrl);
    if ($companyId <= 0) {
        return ['ok' => false, 'error' => 'invalid_company', 'results' => [], 'outcomes' => [], 'failed_count' => 1, 'pending_count' => 0];
    }
    if ($authorization === '') {
        return ['ok' => false, 'error' => 'weixin_auth_missing', 'results' => [], 'outcomes' => [], 'failed_count' => 1, 'pending_count' => 0];
    }
    $openids = array_values(array_unique(array_filter(array_map('trim', $openids))));
    if (empty($openids)) {
        return ['ok' => true, 'results' => [], 'outcomes' => [], 'skipped' => true, 'failed_count' => 0, 'pending_count' => 0];
    }
    $split = crontab_weixin_split_modes($companyId, $openids, $authorization);
    $results = [];
    $outcomes = [];
    foreach (['customer_service', 'template'] as $mode) {
        if (empty($split[$mode])) {
            continue;
        }
        $one = crontab_weixin_post_push($companyId, $authorization, $mode, $title, $content, $split[$mode], $linkUrl, $imageUrl);
        $results[] = $one;
        if (!empty($one['outcomes']) && is_array($one['outcomes'])) {
            foreach ($one['outcomes'] as $oid => $st) {
                $outcomes[$oid] = $st;
            }
        }
    }
    // 名单接口标了 48 小时内，发送接口仍可能拒绝客服消息并要求改模板。无图时改发模板，有图则保持失败。
    if ($imageUrl === '') {
        $retry = [];
        foreach ($outcomes as $oid => $st) {
            $err = isset($st['error']) ? (string)$st['error'] : '';
            if ($st['status'] === 'failed' && $st['mode'] === 'customer_service' && mb_strpos($err, '模板消息') !== false) {
                $retry[] = $oid;
            }
        }
        if (!empty($retry)) {
            $one = crontab_weixin_post_push($companyId, $authorization, 'template', $title, $content, $retry, $linkUrl, '');
            $results[] = $one;
            if (!empty($one['outcomes']) && is_array($one['outcomes'])) {
                foreach ($one['outcomes'] as $oid => $st) {
                    $outcomes[$oid] = $st;
                }
            }
        }
    }
    $failed = 0;
    $pending = 0;
    $sent = 0;
    foreach ($outcomes as $st) {
        if ($st['status'] === 'failed') {
            $failed++;
        } elseif ($st['status'] === 'pending') {
            $pending++;
        } elseif ($st['status'] === 'sent') {
            $sent++;
        }
    }
    return [
        'ok' => ($failed === 0 && $pending === 0),
        'pending' => $pending > 0,
        'failed_count' => $failed,
        'pending_count' => $pending,
        'sent_count' => $sent,
        'results' => $results,
        'outcomes' => $outcomes,
        'image_url' => $imageUrl,
    ];
}

/**
 * 从成员列表建立 user_id → openid。
 */
function crontab_weixin_openid_map(array $userlist)
{
    $map = [];
    foreach ($userlist as $vv) {
        if (!is_array($vv)) {
            continue;
        }
        $uid = '';
        if (isset($vv['user_id']) && $vv['user_id'] !== '' && $vv['user_id'] !== null) {
            $uid = (string)$vv['user_id'];
        } elseif (isset($vv['id']) && $vv['id'] !== '' && $vv['id'] !== null) {
            $uid = (string)$vv['id'];
        }
        if ($uid === '') {
            continue;
        }
        $oid = '';
        if (!empty($vv['weixin_oa_openid'])) {
            $oid = (string)$vv['weixin_oa_openid'];
        } elseif (!empty($vv['openid'])) {
            $oid = (string)$vv['openid'];
        }
        if ($oid !== '') {
            $map[$uid] = $oid;
        }
    }
    return $map;
}

function crontab_weixin_openids_for_users(array $userIds, array $idToOpenid)
{
    $out = [];
    foreach ($userIds as $uid) {
        $uid = trim((string)$uid);
        if ($uid !== '' && isset($idToOpenid[$uid]) && $idToOpenid[$uid] !== '') {
            $out[] = $idToOpenid[$uid];
        }
    }
    return array_values(array_unique($out));
}
