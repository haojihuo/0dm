<?php
/**
 * 企业表单推送：校验关联表单/字段是否仍存在；供启用、到点发送、表单删除回调共用。
 * 校验服务不可用时不得当作「配置有效」。
 */

if (!function_exists('crontab_cloud_curlget')) {
    require __DIR__ . '/cli_cloud.php';
}
if (!function_exists('crontab_filter_from_task')) {
    require __DIR__ . '/cli_filter.php';
}

/**
 * 任务是否依赖表单配置（正文占位、日期字段、筛选、动态接收人等）。
 */
function crontab_task_uses_form_config(array $task)
{
    $types = isset($task['types']) ? (string)$task['types'] : '';
    if ($types === 'form') {
        return true;
    }
    $systemId = crontab_task_system_id($task);
    $columnId = crontab_task_column_id($task);
    if ($systemId > 0 && $columnId > 0) {
        return true;
    }
    $sendmantype = isset($task['sendmantype']) ? (string)$task['sendmantype'] : '';
    if ($sendmantype === 'form') {
        return true;
    }
    $sendman = isset($task['sendman']) ? strtolower((string)$task['sendman']) : '';
    if (strpos($sendman, 'form_designer') !== false) {
        return true;
    }
    $rules = crontab_filter_from_task($task);
    if (!empty(crontab_filter_conditions($rules))) {
        return true;
    }
    $content = isset($task['content']) ? (string)$task['content'] : '';
    if ($content !== '' && preg_match('/\{\{[^{}]+\}\}/u', $content)) {
        return true;
    }
    return false;
}

function crontab_task_system_id(array $task)
{
    foreach (['systemid', 'systemId', 'system_id'] as $k) {
        if (isset($task[$k]) && is_numeric($task[$k]) && intval($task[$k]) > 0) {
            return intval($task[$k]);
        }
    }
    $rules = crontab_filter_from_task($task);
    foreach (['systemId', 'system_id', 'systemid'] as $k) {
        if (isset($rules[$k]) && is_numeric($rules[$k]) && intval($rules[$k]) > 0) {
            return intval($rules[$k]);
        }
    }
    return 0;
}

function crontab_task_column_id(array $task)
{
    foreach (['projectid', 'projectId', 'project_id', 'columnId', 'column_id'] as $k) {
        if (isset($task[$k]) && is_numeric($task[$k]) && intval($task[$k]) > 0) {
            return intval($task[$k]);
        }
    }
    $rules = crontab_filter_from_task($task);
    foreach (['columnId', 'column_id', 'projectid', 'projectId'] as $k) {
        if (isset($rules[$k]) && is_numeric($rules[$k]) && intval($rules[$k]) > 0) {
            return intval($rules[$k]);
        }
    }
    return 0;
}

/**
 * 收集任务实际引用的字段 key（正文占位、日期、筛选、动态接收人）。
 * @return string[]
 */
function crontab_task_referenced_field_keys(array $task)
{
    $keys = [];
    $ignore = [
        'all_staff', 'super_admin_and_admin', 'super_admin_only', 'specified_users',
        'org_tree', 'form_designer', 'all', 'organization', 'specifial', 'form',
    ];

    $content = isset($task['content']) ? (string)$task['content'] : '';
    if ($content !== '' && preg_match_all('/\{\{\s*([^{}]+?)\s*\}\}/u', $content, $m)) {
        foreach ($m[1] as $raw) {
            $k = trim((string)$raw);
            if ($k !== '') {
                $keys[$k] = true;
            }
        }
    }

    $datefield = isset($task['datefield']) ? trim((string)$task['datefield']) : '';
    if ($datefield !== '') {
        $keys[$datefield] = true;
    }

    $rules = crontab_filter_from_task($task);
    foreach (crontab_filter_conditions($rules) as $cond) {
        if (!is_array($cond)) {
            continue;
        }
        $fieldKey = '';
        if (isset($cond['fieldKey'])) {
            $fieldKey = trim((string)$cond['fieldKey']);
        } elseif (isset($cond['field_key'])) {
            $fieldKey = trim((string)$cond['field_key']);
        } elseif (isset($cond['fieldId'])) {
            $fieldKey = trim((string)$cond['fieldId']);
        }
        if ($fieldKey === '' || strpos($fieldKey, '__fixed:') === 0) {
            continue;
        }
        $keys[$fieldKey] = true;
    }

    $memberKeys = [];
    if (!empty($rules['formMemberFieldKeys']) && is_array($rules['formMemberFieldKeys'])) {
        $memberKeys = $rules['formMemberFieldKeys'];
    } elseif (!empty($rules['form_member_field_keys']) && is_array($rules['form_member_field_keys'])) {
        $memberKeys = $rules['form_member_field_keys'];
    }
    $sendmantype = isset($task['sendmantype']) ? (string)$task['sendmantype'] : '';
    if (empty($memberKeys) && $sendmantype === 'form' && isset($task['sendman'])) {
        $memberKeys = explode(',', (string)$task['sendman']);
    }
    foreach ($memberKeys as $mk) {
        $mk = trim((string)$mk);
        if ($mk === '' || in_array(strtolower($mk), $ignore, true)) {
            continue;
        }
        $keys[$mk] = true;
    }

    $conditionRaw = isset($task['condition']) ? $task['condition'] : '';
    if (is_string($conditionRaw) && $conditionRaw !== '') {
        $decoded = json_decode($conditionRaw, true);
        if (is_array($decoded)) {
            $walk = isset($decoded['conditions']) && is_array($decoded['conditions']) ? $decoded['conditions'] : $decoded;
            foreach ($walk as $cond) {
                if (!is_array($cond)) {
                    continue;
                }
                foreach (['fieldKey', 'field_key', 'fieldId', 'field'] as $fk) {
                    if (!isset($cond[$fk])) {
                        continue;
                    }
                    $k = trim((string)$cond[$fk]);
                    if ($k !== '' && strpos($k, '__fixed:') !== 0) {
                        $keys[$k] = true;
                    }
                }
            }
        }
    }

    return array_keys($keys);
}

/**
 * 任务是否引用指定表单；可选再限制是否引用了某批字段。
 */
function crontab_task_matches_form(array $task, $systemId, $columnId, array $deletedFieldKeys = [])
{
    $systemId = intval($systemId);
    $columnId = intval($columnId);
    if ($systemId <= 0 || $columnId <= 0) {
        return false;
    }
    if (crontab_task_system_id($task) !== $systemId || crontab_task_column_id($task) !== $columnId) {
        return false;
    }
    if (empty($deletedFieldKeys)) {
        return true;
    }
    $wanted = [];
    foreach ($deletedFieldKeys as $k) {
        $k = trim((string)$k);
        if ($k !== '') {
            $wanted[$k] = true;
        }
    }
    if (empty($wanted)) {
        return true;
    }
    foreach (crontab_task_referenced_field_keys($task) as $ref) {
        if (isset($wanted[$ref])) {
            return true;
        }
    }
    return false;
}

/**
 * 拉取表单定义字段集合。
 * @return array{ok:bool,unavailable?:bool,missing?:bool,field_keys?:array<string,bool>,http?:int,detail?:string}
 */
function crontab_form_definition_fields($cid, $authorization, $systemId, $columnId)
{
    $systemId = intval($systemId);
    $columnId = intval($columnId);
    if ($systemId <= 0 || $columnId <= 0) {
        return ['ok' => false, 'missing' => true, 'detail' => 'system_or_column_missing'];
    }
    if ($authorization === '' || $authorization === null) {
        return ['ok' => false, 'unavailable' => true, 'detail' => 'authorization_missing'];
    }
    $url = 'https://mp.jdyclouds.com/api/v1/forms/designer/definitions?' . http_build_query([
        'system_id' => $systemId,
        'column_id' => $columnId,
    ]);
    $info = crontab_cloud_curlget($url, $authorization, $cid, ['X-System-Id' => $systemId]);
    if (!is_array($info) || !isset($info['code'])) {
        return ['ok' => false, 'unavailable' => true, 'detail' => 'empty_response'];
    }
    $code = $info['code'];
    if ($code === -1) {
        return ['ok' => false, 'unavailable' => true, 'detail' => is_string($info['data']) ? $info['data'] : 'curl_error'];
    }
    if ($code === 404) {
        return ['ok' => false, 'missing' => true, 'http' => 404];
    }
    if ($code === 401 || $code === 403 || $code >= 500) {
        return ['ok' => false, 'unavailable' => true, 'http' => intval($code), 'detail' => 'auth_or_server_error'];
    }
    if ($code != 1) {
        // 其它非成功：无法确认表单仍可用
        return ['ok' => false, 'unavailable' => true, 'http' => intval($code), 'detail' => 'unexpected_http'];
    }
    $data = $info['data'];
    if (!is_array($data)) {
        return ['ok' => false, 'missing' => true, 'detail' => 'empty_definition'];
    }
    if (isset($data['data']) && is_array($data['data'])) {
        $data = $data['data'];
    }
    // 明确空列表 / 无 id
    if (isset($data['items']) && is_array($data['items']) && count($data['items']) === 0) {
        return ['ok' => false, 'missing' => true, 'detail' => 'empty_items'];
    }
    $def = $data;
    if (isset($data['items']) && is_array($data['items']) && isset($data['items'][0]) && is_array($data['items'][0])) {
        $def = $data['items'][0];
    } elseif (isset($data['list']) && is_array($data['list']) && isset($data['list'][0]) && is_array($data['list'][0])) {
        $def = $data['list'][0];
    }
    $hasId = false;
    foreach (['id', 'definition_id', 'definitionId'] as $k) {
        if (isset($def[$k]) && is_numeric($def[$k]) && intval($def[$k]) > 0) {
            $hasId = true;
            break;
        }
    }
    if (!$hasId && empty($def)) {
        return ['ok' => false, 'missing' => true, 'detail' => 'definition_not_found'];
    }
    $fieldKeys = [];
    crontab_form_collect_field_keys($def, $fieldKeys);
    return ['ok' => true, 'field_keys' => $fieldKeys, 'definition' => $def];
}

function crontab_form_collect_field_keys($node, array &$out)
{
    if (!is_array($node)) {
        return;
    }
    $id = '';
    foreach (['field_id', 'fieldId', 'fieldKey', 'field_key', 'key'] as $k) {
        if (isset($node[$k]) && !is_array($node[$k]) && trim((string)$node[$k]) !== '') {
            $id = trim((string)$node[$k]);
            break;
        }
    }
    if ($id !== '' && strpos($id, '__fixed:') !== 0) {
        $out[$id] = true;
        if (isset($node['name']) && is_string($node['name']) && trim($node['name']) !== '') {
            $out[trim($node['name'])] = true;
        }
        if (isset($node['label']) && is_string($node['label']) && trim($node['label']) !== '') {
            $out[trim($node['label'])] = true;
        }
        if (isset($node['title']) && is_string($node['title']) && trim($node['title']) !== '') {
            $out[trim($node['title'])] = true;
        }
    }
    foreach ($node as $v) {
        if (is_array($v)) {
            crontab_form_collect_field_keys($v, $out);
        }
    }
}

/**
 * 校验任务关联的表单与引用字段。
 * @return array{ok:bool,error?:string,message?:string,missing_fields?:string[],system_id?:int,column_id?:int}
 */
function crontab_validate_task_form_config($cid, $authorization, array $task)
{
    if (!crontab_task_uses_form_config($task)) {
        return ['ok' => true, 'skipped' => true];
    }
    $systemId = crontab_task_system_id($task);
    $columnId = crontab_task_column_id($task);
    if ($systemId <= 0 || $columnId <= 0) {
        // 声称依赖表单但缺定位信息：无法证明有效，按不可用处理（发送/启用不得放行）
        return [
            'ok' => false,
            'error' => 'check_unavailable',
            'message' => '表单定位信息不完整，无法校验',
            'system_id' => $systemId,
            'column_id' => $columnId,
        ];
    }
    $fetched = crontab_form_definition_fields($cid, $authorization, $systemId, $columnId);
    if (!empty($fetched['unavailable'])) {
        return [
            'ok' => false,
            'error' => 'check_unavailable',
            'message' => '表单校验服务暂不可用',
            'system_id' => $systemId,
            'column_id' => $columnId,
            'detail' => isset($fetched['detail']) ? $fetched['detail'] : '',
        ];
    }
    if (!empty($fetched['missing']) || empty($fetched['ok'])) {
        return [
            'ok' => false,
            'error' => 'form_deleted',
            'message' => '关联表单已删除',
            'system_id' => $systemId,
            'column_id' => $columnId,
        ];
    }
    $existing = isset($fetched['field_keys']) && is_array($fetched['field_keys']) ? $fetched['field_keys'] : [];
    $refs = crontab_task_referenced_field_keys($task);
    // 定义能抽出字段清单时才做字段级比对；抽不到时仅确认表单仍在（字段删除靠 Disablecompanyformtasks 事件）
    if (!empty($existing) && !empty($refs)) {
        $missing = [];
        foreach ($refs as $ref) {
            if (!isset($existing[$ref])) {
                $missing[] = $ref;
            }
        }
        if (!empty($missing)) {
            return [
                'ok' => false,
                'error' => 'field_deleted',
                'message' => '引用字段已删除',
                'system_id' => $systemId,
                'column_id' => $columnId,
                'missing_fields' => $missing,
            ];
        }
    }
    return [
        'ok' => true,
        'system_id' => $systemId,
        'column_id' => $columnId,
    ];
}

/**
 * CLI：停用企业任务及关联 timingtask（不刷 cron；调用方按需刷）。
 * @return array{ok:bool,changed:bool,detail?:string}
 */
function crontab_disable_company_form_task(PDO $companyPdo, PDO $platformPdo, $cid, $taskId, $reason = '')
{
    $cid = intval($cid);
    $taskId = intval($taskId);
    if ($cid <= 0 || $taskId <= 0) {
        return ['ok' => false, 'changed' => false, 'detail' => 'invalid_ids'];
    }
    try {
        $stmt = $companyPdo->prepare("SELECT id, status FROM taskmessage WHERE id = :id AND isdel = '0' LIMIT 1");
        $stmt->execute([':id' => $taskId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['ok' => false, 'changed' => false, 'detail' => 'not_found'];
        }
        $changed = false;
        if (!isset($row['status']) || $row['status'] !== '停用') {
            $upd = $companyPdo->prepare("UPDATE taskmessage SET status = '停用' WHERE id = :id");
            $upd->execute([':id' => $taskId]);
            $changed = true;
        }
        $t = $platformPdo->prepare("UPDATE timingtask SET t_status = '停用' WHERE t_cid = :cid AND t_taskid = :tid AND t_platform = 'crontab'");
        $t->execute([':cid' => $cid, ':tid' => $taskId]);
        if ($t->rowCount() > 0) {
            $changed = true;
        }
        try {
            $companyPdo->exec("CREATE TABLE IF NOT EXISTS taskmessagechangerecord(
                `recordid` int(11) NOT NULL AUTO_INCREMENT,
                `taskmessage_id` varchar(100) DEFAULT NULL,
                `admins` varchar(255) DEFAULT NULL,
                `adminid` varchar(100) DEFAULT NULL,
                `content` text DEFAULT NULL,
                `timer` datetime DEFAULT NULL,
                `status` varchar(100) DEFAULT '待生效',
                `isdel` varchar(100) DEFAULT '0',
                PRIMARY KEY (`recordid`),
                KEY `taskmessage_id` (`taskmessage_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $ins = $companyPdo->prepare("INSERT INTO taskmessagechangerecord (taskmessage_id, admins, adminid, content, timer, status, isdel)
                VALUES (:tid, :admins, :adminid, :content, :timer, :status, '0')");
            $ins->execute([
                ':tid' => (string)$taskId,
                ':admins' => 'system',
                ':adminid' => '0',
                ':content' => $reason !== '' ? $reason : '关联表单或字段已删除，自动停用',
                ':timer' => date('Y-m-d H:i:s'),
                ':status' => '停用',
            ]);
        } catch (PDOException $e) {
        }
        return ['ok' => true, 'changed' => $changed];
    } catch (PDOException $e) {
        return ['ok' => false, 'changed' => false, 'detail' => $e->getMessage()];
    }
}
