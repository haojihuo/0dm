<?php
/**
 * 站内信 MQTT 短期订阅凭证（JWT HS256）。
 * 发布口令不得进入前端；前端仅用本模块签发的 subscribe token。
 */

function crontab_mqtt_load_config()
{
	static $cfg = null;
	if ($cfg !== null) {
		return $cfg;
	}
	$settings = dirname(__DIR__) . '/mqtt/settings.php';
	$example = dirname(__DIR__) . '/mqtt/settings.example.php';
	$file = is_file($settings) ? $settings : $example;
	$loaded = is_file($file) ? include $file : [];
	if (!is_array($loaded)) {
		$loaded = [];
	}
	if (empty($loaded['publisher_username']) && !empty($loaded['username'])) {
		$loaded['publisher_username'] = $loaded['username'];
	}
	if (empty($loaded['publisher_password']) && !empty($loaded['password'])) {
		$loaded['publisher_password'] = $loaded['password'];
	}
	// 若已 include 过 mqtt/config.php，合并 GLOBALS（生产可能只改了 config）
	if (isset($GLOBALS['mqttConfig']) && is_array($GLOBALS['mqttConfig'])) {
		$loaded = array_merge($loaded, $GLOBALS['mqttConfig']);
	}
	$cfg = $loaded;
	return $cfg;
}

function crontab_mqtt_b64url_encode($raw)
{
	return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

function crontab_mqtt_b64url_decode($data)
{
	$pad = 4 - (strlen($data) % 4);
	if ($pad < 4) {
		$data .= str_repeat('=', $pad);
	}
	return base64_decode(strtr($data, '-_', '+/'));
}

/**
 * @return array{ok:bool,token?:string,username?:string,topic?:string,client_id?:string,expires_at?:string,expires_in?:int,error?:string}
 */
function crontab_mqtt_issue_subscribe_token($adminid, $ttlSeconds = null)
{
	$adminid = trim((string)$adminid);
	if ($adminid === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $adminid)) {
		return ['ok' => false, 'error' => 'invalid_adminid'];
	}
	$cfg = crontab_mqtt_load_config();
	$secret = '';
	if (!empty($cfg['jwt_secret'])) {
		$secret = (string)$cfg['jwt_secret'];
	} elseif (!empty($cfg['subscribe_jwt_secret'])) {
		$secret = (string)$cfg['subscribe_jwt_secret'];
	}
	if ($secret === '' || strpos($secret, 'change_me') === 0) {
		return ['ok' => false, 'error' => 'jwt_secret_missing'];
	}
	if ($ttlSeconds === null) {
		$ttlSeconds = isset($cfg['jwt_ttl']) ? intval($cfg['jwt_ttl']) : 3600;
	}
	$ttl = intval($ttlSeconds);
	if ($ttl < 60) {
		$ttl = 60;
	}
	if ($ttl > 86400) {
		$ttl = 86400;
	}
	$prefix = !empty($cfg['topic_prefix']) ? rtrim((string)$cfg['topic_prefix'], '/') : 'admin/push';
	$topic = $prefix . '/' . $adminid;
	$now = time();
	$exp = $now + $ttl;
	try {
		$jti = bin2hex(random_bytes(8));
	} catch (Exception $e) {
		$jti = bin2hex(md5(uniqid((string)mt_rand(), true), true));
	}
	$username = 'sub_' . $adminid;
	$payload = [
		'sub' => $adminid,
		'role' => 'subscribe',
		'username' => $username,
		'topics' => [$topic],
		'pub' => false,
		'jti' => $jti,
		'iat' => $now,
		'exp' => $exp,
	];
	$header = ['alg' => 'HS256', 'typ' => 'JWT'];
	$segments = [
		crontab_mqtt_b64url_encode(json_encode($header, JSON_UNESCAPED_UNICODE)),
		crontab_mqtt_b64url_encode(json_encode($payload, JSON_UNESCAPED_UNICODE)),
	];
	$signing = implode('.', $segments);
	$sig = hash_hmac('sha256', $signing, $secret, true);
	$token = $signing . '.' . crontab_mqtt_b64url_encode($sig);
	$clientId = 'web-sub-' . $adminid . '-' . substr($jti, 0, 8);

	$backend = isset($cfg['auth_backend']) ? strtolower(trim((string)$cfg['auth_backend'])) : 'dynsec';
	$brokerPassword = $token;
	if ($backend === 'dynsec' || $backend === '') {
		try {
			$brokerPassword = bin2hex(random_bytes(24));
		} catch (Exception $e) {
			$brokerPassword = bin2hex(md5(uniqid((string)mt_rand(), true), true)) . bin2hex(md5(uniqid('', true), true));
		}
		$ensured = crontab_mqtt_dynsec_ensure_subscriber($adminid, $brokerPassword);
		if (empty($ensured['ok'])) {
			return [
				'ok' => false,
				'error' => isset($ensured['error']) ? $ensured['error'] : 'dynsec_ensure_failed',
				'detail' => isset($ensured['detail']) ? $ensured['detail'] : '',
			];
		}
	}

	return [
		'ok' => true,
		'token' => $token,
		'password' => $brokerPassword,
		'username' => $username,
		'topic' => $topic,
		'client_id' => $clientId,
		'expires_at' => date('c', $exp),
		'expires_in' => $ttl,
		'auth_backend' => $backend === '' ? 'dynsec' : $backend,
	];
}

/**
 * 通过特权脚本在 Mosquitto dynsec 中创建/更新订阅用户 ACL。
 * @return array{ok:bool,error?:string,detail?:string}
 */
function crontab_mqtt_dynsec_ensure_subscriber($adminid, $password)
{
	$adminid = trim((string)$adminid);
	$password = (string)$password;
	if ($adminid === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $adminid) || strlen($password) < 16) {
		return ['ok' => false, 'error' => 'invalid_params'];
	}
	$script = dirname(__DIR__) . '/mqtt/dynsec_ensure_subscriber.sh';
	if (!is_file($script)) {
		return ['ok' => false, 'error' => 'ensure_script_missing'];
	}
	$cmd = 'sudo -n ' . escapeshellarg($script) . ' ' . escapeshellarg($adminid) . ' ' . escapeshellarg($password) . ' 2>&1';
	$output = [];
	$code = 1;
	@exec($cmd, $output, $code);
	$detail = implode("\n", $output);
	if ($code !== 0) {
		return ['ok' => false, 'error' => 'dynsec_ensure_failed', 'detail' => $detail];
	}
	return ['ok' => true, 'detail' => $detail];
}

/**
 * @return array{ok:bool,adminid?:string,topics?:string[],username?:string,error?:string}
 */
function crontab_mqtt_verify_subscribe_token($token)
{
	$token = trim((string)$token);
	if ($token === '' || substr_count($token, '.') !== 2) {
		return ['ok' => false, 'error' => 'invalid_token'];
	}
	$cfg = crontab_mqtt_load_config();
	$secret = '';
	if (!empty($cfg['jwt_secret'])) {
		$secret = (string)$cfg['jwt_secret'];
	} elseif (!empty($cfg['subscribe_jwt_secret'])) {
		$secret = (string)$cfg['subscribe_jwt_secret'];
	}
	if ($secret === '') {
		return ['ok' => false, 'error' => 'jwt_secret_missing'];
	}
	list($h, $p, $s) = explode('.', $token, 3);
	$signing = $h . '.' . $p;
	$expect = crontab_mqtt_b64url_encode(hash_hmac('sha256', $signing, $secret, true));
	if (!hash_equals($expect, $s)) {
		return ['ok' => false, 'error' => 'bad_signature'];
	}
	$payload = json_decode(crontab_mqtt_b64url_decode($p), true);
	if (!is_array($payload)) {
		return ['ok' => false, 'error' => 'bad_payload'];
	}
	if (empty($payload['exp']) || intval($payload['exp']) < time()) {
		return ['ok' => false, 'error' => 'expired'];
	}
	if (isset($payload['role']) && $payload['role'] !== 'subscribe') {
		return ['ok' => false, 'error' => 'role_denied'];
	}
	if (!empty($payload['pub'])) {
		return ['ok' => false, 'error' => 'publish_denied'];
	}
	$adminid = isset($payload['sub']) ? (string)$payload['sub'] : '';
	if ($adminid === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $adminid)) {
		return ['ok' => false, 'error' => 'invalid_adminid'];
	}
	$topics = [];
	if (!empty($payload['topics']) && is_array($payload['topics'])) {
		foreach ($payload['topics'] as $t) {
			$t = (string)$t;
			if ($t !== '') {
				$topics[] = $t;
			}
		}
	}
	$prefix = !empty($cfg['topic_prefix']) ? rtrim((string)$cfg['topic_prefix'], '/') : 'admin/push';
	$expected = $prefix . '/' . $adminid;
	if (empty($topics)) {
		$topics = [$expected];
	}
	foreach ($topics as $t) {
		if ($t !== $expected) {
			return ['ok' => false, 'error' => 'topic_mismatch'];
		}
	}
	return [
		'ok' => true,
		'adminid' => $adminid,
		'topics' => $topics,
		'username' => isset($payload['username']) ? (string)$payload['username'] : ('sub_' . $adminid),
	];
}

/**
 * Broker HTTP 鉴权回调逻辑。
 * acc: 0=connect, 1=subscribe/read, 2=publish/write（与常见 auth plugin 一致）
 * @return bool
 */
function crontab_mqtt_broker_authorize($username, $password, $topic, $acc)
{
	$acc = intval($acc);
	$username = trim((string)$username);
	$password = trim((string)$password);
	$topic = trim((string)$topic);
	$cfg = crontab_mqtt_load_config();

	$pubUser = !empty($cfg['publisher_username']) ? (string)$cfg['publisher_username'] : (isset($cfg['username']) ? (string)$cfg['username'] : '');
	$pubPass = !empty($cfg['publisher_password']) ? (string)$cfg['publisher_password'] : (isset($cfg['password']) ? (string)$cfg['password'] : '');
	$prefix = !empty($cfg['topic_prefix']) ? rtrim((string)$cfg['topic_prefix'], '/') : 'admin/push';

	if ($pubUser !== '' && $username === $pubUser) {
		if ($pubPass === '' || !hash_equals($pubPass, $password)) {
			return false;
		}
		if ($acc === 0) {
			return true;
		}
		if ($acc === 1) {
			return !empty($cfg['publisher_can_subscribe']);
		}
		if ($acc === 2) {
			return $topic === $prefix || strpos($topic, $prefix . '/') === 0;
		}
		return false;
	}

	$verified = crontab_mqtt_verify_subscribe_token($password);
	if (empty($verified['ok'])) {
		return false;
	}
	$adminid = $verified['adminid'];
	$expectUser = 'sub_' . $adminid;
	if ($username !== $expectUser && $username !== $adminid) {
		return false;
	}
	if ($acc === 0) {
		return true;
	}
	if ($acc === 2) {
		return false;
	}
	if ($acc === 1) {
		return $topic === ($prefix . '/' . $adminid);
	}
	return false;
}
