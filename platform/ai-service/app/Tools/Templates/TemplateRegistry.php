<?php

namespace App\Tools\Templates;

use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use Illuminate\Support\Facades\Log;

/**
 * 内置模板：同目录下的 *.json，每个是一份可直接复制成企业工具的定义。
 * 不落库——企业「从模板创建」时才复制成 ai_tools 一行（source=builtin, source_key=模板 key）。
 */
final class TemplateRegistry
{
    /** @var array<string, array<string, mixed>>|null */
    private ?array $cache = null;

    /** @return list<array<string, mixed>> 列表用：去掉 definition 细节，只留概要 */
    public function summaries(): array
    {
        $out = [];
        foreach ($this->all() as $t) {
            $out[] = [
                'key' => $t['key'],
                'name' => $t['name'],
                'description' => $t['description'],
                'icon' => $t['icon'],
                'category' => $t['category'],
                'level' => $t['level'],
                'scenes' => $t['scenes'],
                'inputs' => array_map(static fn (array $p): array => ['key' => $p['key'], 'label' => $p['label'], 'type' => $p['type'], 'required' => (bool) ($p['required'] ?? false)], $t['definition']['inputs']),
                'outputs' => array_map(static fn (array $p): array => ['key' => $p['key'], 'label' => $p['label'], 'type' => $p['type']], $t['definition']['outputs'] ?? []),
                'dynamic_outputs' => (bool) ($t['definition']['dynamic_outputs'] ?? false),
                'mode' => $t['definition']['logic']['mode'] ?? 'prompt',
                'needs_ocr' => self::needsOcr($t['definition']),
            ];
        }

        return $out;
    }

    /** 用到标准证照识别的模板（单步的 OCR 工具，或工作流里有证照识别节点）：没配 OCR 密钥时不展示、不能创建 */
    public static function needsOcr(array $definition): bool
    {
        $logic = is_array($definition['logic'] ?? null) ? $definition['logic'] : [];
        if (($logic['mode'] ?? 'prompt') === 'ocr') {
            return true;
        }
        foreach ((array) ($logic['workflow']['nodes'] ?? []) as $n) {
            if (is_array($n) && ($n['type'] ?? '') === 'ocr') {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    public function get(string $key): ?array
    {
        return $this->all()[$key] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $this->cache = [];
        foreach (glob(__DIR__.'/*.json') ?: [] as $file) {
            $raw = json_decode((string) file_get_contents($file), true);
            if (! is_array($raw) || ! is_string($raw['key'] ?? null)) {
                Log::warning('ai_tool.template_invalid', ['file' => basename($file)]);

                continue;
            }
            try {
                // 启动期校验一遍，坏模板直接暴露
                ToolDefinition::fromArray((array) ($raw['definition'] ?? []));
            } catch (ToolDefinitionException $e) {
                Log::error('ai_tool.template_invalid', ['file' => basename($file), 'errors' => $e->errors]);

                continue;
            }
            $this->cache[$raw['key']] = [
                'key' => $raw['key'],
                'name' => (string) ($raw['name'] ?? $raw['key']),
                'description' => (string) ($raw['description'] ?? ''),
                'icon' => (string) ($raw['icon'] ?? 'MagicStick'),
                'category' => (string) ($raw['category'] ?? 'custom'),
                'level' => (string) ($raw['level'] ?? 'L1'),
                'scenes' => array_values(array_filter((array) ($raw['scenes'] ?? []), 'is_string')),
                'order' => (int) ($raw['order'] ?? 100),
                'definition' => $raw['definition'],
            ];
        }
        uasort($this->cache, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return $this->cache;
    }
}
