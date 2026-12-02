<?php

namespace App\Billing;

use RuntimeException;

/**
 * 额度拒绝。两种：
 *  - AI_NOT_IN_PLAN（403）：套餐额度为 0，当前套餐不含 AI 能力
 *  - AI_QUOTA_EXCEEDED（409）：本月额度用完（或余额不够这个动作的起步点数）
 * 响应体带 used / limit / resets_at，前端据此画提示和升级入口。
 */
final class QuotaException extends RuntimeException
{
    /** @param  array<string, mixed>  $summary */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $summary,
    ) {
        parent::__construct($message);
    }

    /** @param  array<string, mixed>  $summary */
    public static function notInPlan(array $summary): self
    {
        return new self(
            'AI_NOT_IN_PLAN',
            '当前套餐不包含 AI 能力（AI 生成系统 / AI 问数），请联系管理员升级套餐。已生成的系统不受影响，可继续使用。',
            403,
            $summary,
        );
    }

    /** @param  array<string, mixed>  $summary */
    public static function exceeded(array $summary, float $need = 0.0): self
    {
        $limit = number_format((float) ($summary['limit'] ?? 0));
        $used = number_format((float) ($summary['used'] ?? 0));
        $reset = (string) ($summary['resets_at_label'] ?? '下月 1 日');
        $remaining = (float) ($summary['remaining'] ?? 0);
        $head = $need > 0 && $remaining > 0
            ? "本月 AI 额度不足（已用 {$used} / {$limit} 点，剩余 ".number_format($remaining, 1)." 点，{$reset}重置），这个操作至少需要 ".number_format($need).' 点'
            : "本月 AI 额度已用完（{$used} / {$limit} 点，{$reset}重置）";

        return new self(
            'AI_QUOTA_EXCEEDED',
            "{$head}。已生成的系统不受影响，可继续使用；如需继续使用 AI，请升级套餐。",
            409,
            $summary,
        );
    }

    /** @return array<string, mixed> */
    public function toResponse(): array
    {
        return [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'quota' => $this->summary,
        ];
    }
}
