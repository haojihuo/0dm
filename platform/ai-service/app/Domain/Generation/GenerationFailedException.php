<?php

namespace App\Domain\Generation;

use App\Domain\Generation\Contract\ValidationResult;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\DeepSeek\TokenUsage;
use RuntimeException;

/**
 * 生成失败（传输层重试与回灌修正都用尽之后）。
 *
 * 带上最后一次的产出与校验结果：阶段服务可以据此降级 —— 例如打印模板
 * 直接换成模式库骨架，而不是让整个流程卡死。
 */
class GenerationFailedException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly Stage $stage,
        public readonly ?ValidationResult $validation = null,
        public readonly mixed $partialValue = null,
        public readonly ?TokenUsage $usage = null,
        public readonly bool $isTransport = false,
    ) {
        parent::__construct($message);
    }

    public static function transport(Stage $stage, DeepSeekException $e): self
    {
        return new self(
            "「{$stage->label()}」阶段调用 DeepSeek 失败：{$e->getMessage()}",
            $stage,
            isTransport: true,
        );
    }

    public static function validation(
        Stage $stage,
        ValidationResult $validation,
        mixed $partialValue = null,
        ?TokenUsage $usage = null,
    ): self {
        $count = count($validation->errors());

        return new self(
            "「{$stage->label()}」阶段的生成结果经过修正后仍有 {$count} 项错误。",
            $stage,
            $validation,
            $partialValue,
            $usage,
        );
    }

    public static function missing(Stage $stage, string $key): self
    {
        return new self("「{$stage->label()}」阶段未收到 {$key} 的生成结果。", $stage);
    }

    /** 可降级的前提是拿到了部分结果，纯传输失败只能重试 */
    public function canDegrade(): bool
    {
        return ! $this->isTransport && $this->partialValue !== null;
    }
}
