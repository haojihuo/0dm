<?php

namespace App\Bridge;

use Illuminate\Http\Request;

/**
 * 系统间调用的 HMAC-SHA256 请求签名。
 *
 * 入站（普惠智巡 → /bridge/v1/*）：头 X-Bridge-System / X-Bridge-Timestamp / X-Bridge-Nonce / X-Bridge-Signature(sha256=hex)，
 * canonical 串按 config('bridge.hmac.canonical') 模板拼，path 用公网路径（含 /bridge-api 前缀）。
 * 头名、模板、时间戳单位都可配，以便和《对接契约v1》逐字对齐。
 */
final class PeerHmac
{
    /** @param array<string, mixed> $cfg config('bridge.hmac') */
    public function __construct(
        private readonly array $cfg,
        private readonly string $peerCode,
        private readonly string $inboundSecret,
        private readonly string $outboundSecret,
        private readonly string $publicPrefix,
    ) {}

    /**
     * @return array{system: string, timestamp: string, nonce: string}
     *
     * @throws BridgeException
     */
    public function verify(Request $request): array
    {
        if ($this->inboundSecret === '') {
            throw new BridgeException('BRIDGE_NOT_CONFIGURED', '桥未配置 BRIDGE_INBOUND_SECRET', 503);
        }
        $system = trim((string) $request->header($this->h('header_system'), ''));
        $timestamp = trim((string) $request->header($this->h('header_timestamp'), ''));
        $nonce = trim((string) $request->header($this->h('header_nonce'), ''));
        $signature = trim((string) $request->header($this->h('header_signature'), ''));

        if ($system !== $this->peerCode) {
            throw BridgeException::unauthorized('HMAC_SYSTEM_MISMATCH', '调用方系统编码不正确');
        }
        if ($timestamp === '' || ! is_numeric($timestamp)) {
            throw BridgeException::unauthorized('HMAC_TIMESTAMP_MISSING', '缺少时间戳');
        }
        $ts = (int) $timestamp;
        if (($this->cfg['timestamp_unit'] ?? 's') === 'ms' || $ts > 100000000000) {
            $ts = intdiv($ts, 1000);
        }
        if (abs(time() - $ts) > (int) ($this->cfg['skew'] ?? 300)) {
            throw BridgeException::unauthorized('HMAC_TIMESTAMP_SKEW', '请求时间戳超出允许窗口');
        }
        if ($signature === '') {
            throw BridgeException::unauthorized('HMAC_SIGNATURE_MISSING', '缺少签名');
        }
        $prefix = (string) ($this->cfg['signature_prefix'] ?? '');
        if ($prefix !== '' && str_starts_with(strtolower($signature), strtolower($prefix))) {
            $signature = substr($signature, strlen($prefix));
        }
        $expected = $this->compute(
            $request->getMethod(),
            $this->publicPath($request),
            $request->getQueryString() ?? '',
            $timestamp,
            $nonce,
            (string) $request->getContent(),
            $this->inboundSecret
        );
        if (! hash_equals($expected, strtolower($signature))) {
            throw BridgeException::unauthorized('HMAC_BAD_SIGNATURE', '请求签名不正确');
        }

        return ['system' => $system, 'timestamp' => $timestamp, 'nonce' => $nonce];
    }

    /**
     * 给调普惠智巡 /api/bridge/v1/* 用的签名头。
     *
     * @return array<string, string>
     */
    public function signHeaders(string $method, string $path, string $query, string $body, string $selfCode): array
    {
        $ts = (string) ((($this->cfg['timestamp_unit'] ?? 's') === 'ms') ? (int) (microtime(true) * 1000) : time());
        $nonce = bin2hex(random_bytes(12));
        $sig = $this->compute($method, $path, $query, $ts, $nonce, $body, $this->outboundSecret);

        return [
            $this->h('header_system') => $selfCode,
            $this->h('header_timestamp') => $ts,
            $this->h('header_nonce') => $nonce,
            $this->h('header_signature') => ((string) ($this->cfg['signature_prefix'] ?? '')).$sig,
        ];
    }

    public function compute(string $method, string $path, string $query, string $timestamp, string $nonce, string $body, string $secret): string
    {
        $template = (string) ($this->cfg['canonical'] ?? '{timestamp}\n{method}\n{target}\n{body_sha256}');
        $template = str_replace(['\\n', '\\t'], ["\n", "\t"], $template);
        $canonical = strtr($template, [
            '{method}' => strtoupper($method),
            '{path}' => $path,
            '{query}' => $query,
            '{target}' => $query !== '' ? $path.'?'.$query : $path,
            '{timestamp}' => $timestamp,
            '{nonce}' => $nonce,
            '{body}' => $body,
            '{body_sha256}' => hash('sha256', $body),
            '{body_md5}' => md5($body),
        ]);

        return hash_hmac('sha256', $canonical, $secret);
    }

    /** 公网路径：nginx 去掉了 /bridge-api，签名按 /bridge-api/bridge/v1/events 还原 */
    public function publicPath(Request $request): string
    {
        $path = '/'.ltrim($request->getPathInfo(), '/');
        $forwarded = trim((string) $request->header('X-Forwarded-Prefix', ''));
        $prefix = $forwarded !== '' ? '/'.trim($forwarded, '/') : $this->publicPrefix;
        if ($prefix === '/' || str_starts_with($path, $prefix.'/')) {
            return $path;
        }

        return $prefix.$path;
    }

    private function h(string $key): string
    {
        return (string) ($this->cfg[$key] ?? '');
    }
}
