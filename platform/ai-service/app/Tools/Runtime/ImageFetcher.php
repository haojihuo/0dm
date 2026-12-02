<?php

namespace App\Tools\Runtime;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 把表单里的图片值（URL / data: / 本地相对路径）取成 base64，供视觉模型与 OCR 使用。
 *
 * 只允许白名单域名（本站、OSS、配置里额外给的），拒绝内网地址，限制大小与张数。
 */
class ImageFetcher
{
    private const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'];

    /**
     * @return array{mime: string, base64: string, bytes: int, source: string}
     */
    public function fetch(string $source): array
    {
        $source = trim($source);
        if ($source === '') {
            throw ToolException::badRequest('图片地址为空');
        }

        if (str_starts_with($source, 'data:')) {
            return $this->fromDataUrl($source);
        }

        $maxBytes = max(1, (int) config('tools.image.max_mb', 10)) * 1024 * 1024;

        // 相对路径 / 本站绝对地址：优先直接读本地上传目录（不经 CDN 绕回自己），否则拼到本站地址走 HTTP
        $local = $this->readLocal($source);
        if ($local !== null) {
            return $this->fromBinary($local, $source, $maxBytes);
        }
        if (str_starts_with($source, '/')) {
            $base = rtrim((string) config('tools.image.public_base', ''), '/');
            if ($base === '') {
                throw ToolException::badRequest('图片是相对地址但未配置站点地址（JDY2_PUBLIC_BASE）');
            }
            $source = $base.$source;
        }

        $this->assertAllowed($source);

        try {
            $response = Http::timeout((int) config('tools.image.timeout', 20))
                ->withOptions(['allow_redirects' => ['max' => 2]])
                ->get($source);
        } catch (Throwable $e) {
            throw ToolException::unavailable('下载图片失败：'.$e->getMessage(), retryable: true);
        }
        if (! $response->successful()) {
            throw ToolException::badRequest('下载图片失败（HTTP '.$response->status().'）：'.$this->shortUrl($source));
        }

        return $this->fromBinary($response->body(), $source, $maxBytes, $response->header('Content-Type'));
    }

    /**
     * 相对路径（/storage/x.png）或本站 / OSS 域名下的绝对地址，若配置了 AI_TOOL_LOCAL_PUBLIC_ROOT 就直接读磁盘。
     * 返回 null 表示不是本地可读的地址，调用方继续走 HTTP。
     */
    private function readLocal(string $source): ?string
    {
        $root = rtrim((string) config('tools.image.local_public_root', ''), '/\\');
        if ($root === '') {
            return null;
        }
        $parts = parse_url($source);
        if ($parts === false) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== '' && ! in_array($host, $this->ownHosts(), true)) {
            return null;
        }
        $rel = rawurldecode(ltrim((string) ($parts['path'] ?? ''), '/'));
        // 防穿越：按段检查，不用 realpath 比前缀（上传目录 public/storage 是指向 storage/app/public 的 symlink，realpath 会跳出 root）
        if ($rel === '' || str_contains($rel, "\0") || in_array('..', explode('/', str_replace('\\', '/', $rel)), true)) {
            return null;
        }
        $path = $root.'/'.$rel;
        if (! is_file($path)) {
            return null;
        }

        return (string) file_get_contents($path);
    }

    /** 本站 / OSS 的域名（小写） */
    private function ownHosts(): array
    {
        $hosts = [];
        foreach (['tools.image.public_base', 'tools.image.oss_public_url'] as $key) {
            $h = parse_url((string) config($key, ''), PHP_URL_HOST);
            if (is_string($h) && $h !== '') {
                $hosts[] = strtolower($h);
            }
        }

        return array_values(array_unique($hosts));
    }

    /** @return array{mime: string, base64: string, bytes: int, source: string} */
    private function fromDataUrl(string $url): array
    {
        if (preg_match('#^data:(image/[a-z0-9.+-]+);base64,(.+)$#is', $url, $m) !== 1) {
            throw ToolException::badRequest('图片 data URL 格式不正确');
        }
        $mime = strtolower($m[1]);
        $bin = base64_decode($m[2], true);
        if ($bin === false) {
            throw ToolException::badRequest('图片 data URL 无法解码');
        }

        return $this->fromBinary($bin, 'data:', max(1, (int) config('tools.image.max_mb', 10)) * 1024 * 1024, $mime);
    }

    /** @return array{mime: string, base64: string, bytes: int, source: string} */
    private function fromBinary(string $bin, string $source, int $maxBytes, ?string $hintMime = null): array
    {
        $bytes = strlen($bin);
        if ($bytes === 0) {
            throw ToolException::badRequest('图片内容为空：'.$this->shortUrl($source));
        }
        if ($bytes > $maxBytes) {
            throw ToolException::badRequest(sprintf('图片超过 %d MB 上限：%s', (int) ($maxBytes / 1024 / 1024), $this->shortUrl($source)));
        }

        $mime = $this->sniff($bin) ?? ($hintMime !== null ? strtolower(trim(explode(';', $hintMime)[0])) : null);
        if ($mime === null || ! in_array($mime, self::MIMES, true)) {
            throw ToolException::badRequest('不是支持的图片格式（jpg / png / webp / gif / bmp）：'.$this->shortUrl($source));
        }

        return ['mime' => $mime, 'base64' => base64_encode($bin), 'bytes' => $bytes, 'source' => $source];
    }

    private function sniff(string $bin): ?string
    {
        $head = substr($bin, 0, 12);

        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($head, 'GIF8') => 'image/gif',
            str_starts_with($head, 'BM') => 'image/bmp',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }

    private function assertAllowed(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw ToolException::badRequest('图片地址不合法：'.$this->shortUrl($url));
        }

        $allowed = $this->allowedHosts();
        foreach ($allowed as $pattern) {
            if ($pattern === $host || ($pattern !== '' && str_ends_with($host, '.'.$pattern))) {
                return;
            }
        }

        // 不在白名单：拒绝内网 / 本机，其它公网地址放行（用户表单里可能贴外链图）
        if ($this->isPrivateHost($host)) {
            throw ToolException::forbidden('不允许抓取内网地址的图片');
        }
    }

    /** @return list<string> */
    private function allowedHosts(): array
    {
        $hosts = (array) config('tools.image.allow_hosts', []);
        foreach (['tools.image.public_base', 'tools.image.oss_public_url'] as $key) {
            $h = parse_url((string) config($key, ''), PHP_URL_HOST);
            if (is_string($h) && $h !== '') {
                $hosts[] = $h;
            }
        }

        return array_values(array_unique(array_map('strtolower', array_filter($hosts, 'is_string'))));
    }

    private function isPrivateHost(string $host): bool
    {
        if (in_array($host, ['localhost', '0.0.0.0', '::1'], true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return true;
        }
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private function shortUrl(string $url): string
    {
        return mb_strlen($url) > 80 ? mb_substr($url, 0, 77).'…' : $url;
    }
}
