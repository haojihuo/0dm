<?php

namespace App\Platform;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 向平台微服务（company-service）问成员 / 部门 / 管理员等级。只读，带缓存，带 X-Company-Id / X-User-Id。
 * 与 ai-service 的 CompanyProbe 同一套调用方式（上游既有接口，代码零改动）。
 * 出错一律当作「没有」——拿不到成员信息就当 employee、无部门，权限只会更小不会更大。
 */
final class PlatformProbe
{
    /** @param array{company_url:string, users_url:string, cache_ttl:int} $cfg */
    public function __construct(private readonly array $cfg) {}

    /**
     * 成员画像：等级、部门。先查成员列表里 user_id 匹配的那条（接口按 iam id 取详情，这里只有平台 user_id）。
     *
     * @return array{user_id:int, display_name:?string, level:string, dept_ids:list<int>, primary_dept_id:?int, found:bool}
     */
    public function member(int $companyId, int $userId): array
    {
        $empty = ['user_id' => $userId, 'display_name' => null, 'level' => 'employee', 'dept_ids' => [], 'primary_dept_id' => null, 'found' => false];
        if ($companyId <= 0 || $userId <= 0) {
            return $empty;
        }

        return Cache::remember("hs:member:{$companyId}:{$userId}", $this->ttl(), function () use ($companyId, $userId, $empty): array {
            $level = $this->permissionLevel($companyId, $userId);
            $row = $this->findMemberRow($companyId, $userId);
            if ($row === null) {
                return $level === '' ? $empty : array_merge($empty, ['level' => $level]);
            }
            $deptIds = [];
            foreach ((array) ($row['departments'] ?? []) as $d) {
                if (is_array($d) && isset($d['dept_id'])) {
                    $deptIds[] = (int) $d['dept_id'];
                }
            }
            $primary = isset($row['primary_dept_id']) ? (int) $row['primary_dept_id'] : null;
            if ($primary !== null && $primary > 0 && ! in_array($primary, $deptIds, true)) {
                $deptIds[] = $primary;
            }

            return [
                'user_id' => $userId,
                'display_name' => isset($row['display_name']) ? (string) $row['display_name'] : null,
                'level' => $level !== '' ? $level : (string) ($row['permission_level'] ?? 'employee'),
                'dept_ids' => array_values(array_unique($deptIds)),
                'primary_dept_id' => $primary,
                'found' => true,
            ];
        });
    }

    /** super_admin / admin / employee / ''（拿不到） */
    public function permissionLevel(int $companyId, int $userId): string
    {
        $body = $this->get($companyId, $userId, '/api/v1/internal/admin-perm/effective', ['user_id' => $userId]);
        $level = $body['permission_level'] ?? '';

        return is_string($level) ? $level : '';
    }

    public function isCompanyAdmin(int $companyId, int $userId): bool
    {
        return in_array($this->member($companyId, $userId)['level'], ['super_admin', 'admin'], true);
    }

    /**
     * 成员搜索（给选人组件）。返回精简字段，手机号不出去（字段级脱敏在网关侧）。
     *
     * @return list<array{user_id:int, display_name:?string, level:string, primary_dept_id:?int, primary_dept_name:?string, dept_ids:list<int>}>
     */
    public function searchMembers(int $companyId, int $actorUserId, ?string $keyword, ?int $deptId, int $limit = 50): array
    {
        $query = ['page' => 1, 'page_size' => max(1, min(100, $limit))];
        if ($keyword !== null && $keyword !== '') {
            $query['keyword'] = $keyword;
        }
        if ($deptId !== null && $deptId > 0) {
            $query['dept_id'] = $deptId;
        }
        $body = $this->get($companyId, $actorUserId, '/api/v1/org/members', $query);
        $out = [];
        foreach ((array) ($body['items'] ?? []) as $m) {
            if (! is_array($m)) {
                continue;
            }
            $deptIds = [];
            foreach ((array) ($m['departments'] ?? []) as $d) {
                if (is_array($d) && isset($d['dept_id'])) {
                    $deptIds[] = (int) $d['dept_id'];
                }
            }
            $out[] = [
                'user_id' => (int) ($m['user_id'] ?? 0),
                'display_name' => isset($m['display_name']) ? (string) $m['display_name'] : null,
                'level' => (string) ($m['permission_level'] ?? 'employee'),
                'primary_dept_id' => isset($m['primary_dept_id']) ? (int) $m['primary_dept_id'] : null,
                'primary_dept_name' => isset($m['primary_department_name']) ? (string) $m['primary_department_name'] : null,
                'dept_ids' => $deptIds,
            ];
        }

        return $out;
    }

    /** 部门树（原样返回 company-service 的 items） @return list<array<string, mixed>> */
    public function deptTree(int $companyId, int $actorUserId): array
    {
        return Cache::remember("hs:depts:{$companyId}", $this->ttl(), function () use ($companyId, $actorUserId): array {
            $body = $this->get($companyId, $actorUserId, '/api/v1/org/depts/tree');
            $items = $body['items'] ?? [];

            return is_array($items) ? array_values($items) : [];
        });
    }

    /** 企业名称（PM 用来把它从搜索词里剔除；拿不到返回空串）。 */
    public function companyName(int $companyId, int $actorUserId): string
    {
        return Cache::remember("hs:company_name:{$companyId}", $this->ttl(), function () use ($companyId, $actorUserId): string {
            $body = $this->get($companyId, $actorUserId, '/api/v1/companies/'.$companyId);
            $name = $body['name'] ?? ($body['data']['name'] ?? '');

            return is_string($name) ? trim($name) : '';
        });
    }

    /**
     * 企业里已有的 CUBE 系统（PM 的「参考已有系统」上下文；只读名称 / 描述）。
     *
     * @return list<array{id:int, name:string, description:?string}>
     */
    public function systemApps(int $companyId, int $actorUserId): array
    {
        $body = $this->get($companyId, $actorUserId, '/api/v1/system-apps', ['page' => 1, 'page_size' => 100]);
        $out = [];
        foreach ((array) ($body['items'] ?? $body['data'] ?? []) as $a) {
            if (is_array($a) && isset($a['id'])) {
                $out[] = ['id' => (int) $a['id'], 'name' => (string) ($a['name'] ?? ''), 'description' => isset($a['description']) ? (string) $a['description'] : null];
            }
        }

        return $out;
    }

    /**
     * 某个 CUBE 系统的栏目树（表单 / 看板 / 聚合的名称结构，不含数据）。
     *
     * @return list<array<string, mixed>>
     */
    public function columnsTree(int $companyId, int $actorUserId, int $systemAppId): array
    {
        $body = $this->get($companyId, $actorUserId, "/api/v1/system-apps/{$systemAppId}/columns/tree");
        $items = $body['items'] ?? $body['data'] ?? [];

        return is_array($items) ? array_values($items) : [];
    }

    /** @return array<string, mixed>|null */
    private function findMemberRow(int $companyId, int $userId): ?array
    {
        // 成员列表最多翻 5 页（500 人）找 user_id；企业再大就要 company-service 提供按 user_id 查的接口
        for ($page = 1; $page <= 5; $page++) {
            $body = $this->get($companyId, $userId, '/api/v1/org/members', ['page' => $page, 'page_size' => 100]);
            $items = (array) ($body['items'] ?? []);
            foreach ($items as $m) {
                if (is_array($m) && (int) ($m['user_id'] ?? 0) === $userId) {
                    return $m;
                }
            }
            if (count($items) < 100) {
                break;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>|null
     */
    private function get(int $companyId, int $userId, string $path, array $query = []): ?array
    {
        $base = $this->cfg['company_url'];
        if ($base === '') {
            return null;
        }
        try {
            $headers = ['X-Company-Id' => (string) $companyId];
            if ($userId > 0) {
                $headers['X-User-Id'] = (string) $userId;
            }
            $resp = Http::timeout(8)->acceptJson()->withHeaders($headers)->get($base.$path, $query);
            $body = $resp->successful() ? $resp->json() : null;

            return is_array($body) ? $body : null;
        } catch (Throwable $e) {
            Log::warning('hs.platform_probe_failed', ['company_id' => $companyId, 'path' => $path, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function ttl(): int
    {
        return max(1, (int) ($this->cfg['cache_ttl'] ?? 60));
    }
}
