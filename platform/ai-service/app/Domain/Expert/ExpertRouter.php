<?php

namespace App\Domain\Expert;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Models\AiExpert;
use Illuminate\Support\Facades\Log;

/**
 * 判断一句需求归哪位专家管。
 *
 * 失败一律降级成「没匹配到」而不是抛错：路由只决定生成得专不专业，决定不了
 * 能不能生成。模型抽风、Key 没配、候选为空，都应该安静地退回通用流程，而不是
 * 让用户连个通用系统都拿不到。
 */
class ExpertRouter
{
    /**
     * 低于这个分就不用专家。
     *
     * 定在 0.6 而不是更低：选错专家产出的是一套「形似而神不似」的系统，用户
     * 得逐个模块看才发现不对；退回通用只是浅一点，一眼就能看出来该补什么。
     * 错得明显比错得隐蔽好。
     */
    public const CONFIDENCE_FLOOR = 0.6;

    public function __construct(
        private readonly DeepSeekClient $client,
        private readonly RoutePrompt $prompt,
        private readonly ExpertService $experts,
    ) {}

    /**
     * @return array{
     *     expert_code: string|null,
     *     expert_id: int|null,
     *     expert_name: string|null,
     *     confidence: float,
     *     reason: string,
     *     system_type: string|null
     * }
     */
    public function route(int $companyId, string $requirement): array
    {
        $requirement = trim($requirement);
        $candidates = $this->experts->visible($companyId, true);

        if ($requirement === '' || $candidates->isEmpty() || ! $this->client->isConfigured()) {
            return $this->miss('没有可用的专家，按通用流程生成。');
        }

        try {
            $result = $this->client->chatJson([
                ['role' => 'system', 'content' => $this->prompt->system()],
                ['role' => 'user', 'content' => $this->prompt->user($requirement, $this->describe($candidates->all()))],
            ], $this->prompt->options())->json();
        } catch (DeepSeekException $e) {
            Log::warning('ai.expert.route_failed', ['error' => $e->getMessage()]);

            return $this->miss('意图识别未能完成，按通用流程生成。');
        }

        $systemType = $this->text($result['system_type'] ?? null) ?: null;
        $reason = $this->text($result['reason'] ?? null) ?: '未说明判断依据。';
        $confidence = $this->confidence($result['confidence'] ?? null);
        $code = $this->text($result['expert_code'] ?? null);

        // 模型偶尔会编一个不存在的 code，或把专家名字填进来。对不上就当没匹配
        $expert = $code === '' ? null : $candidates->firstWhere('code', $code);

        if ($expert === null || $confidence < self::CONFIDENCE_FLOOR) {
            return [
                'expert_code' => null,
                'expert_id' => null,
                'expert_name' => null,
                'confidence' => $confidence,
                'reason' => $reason,
                'system_type' => $systemType,
            ];
        }

        return [
            'expert_code' => $expert->code,
            'expert_id' => $expert->id,
            'expert_name' => $expert->name,
            'confidence' => $confidence,
            'reason' => $reason,
            'system_type' => $systemType,
        ];
    }

    /**
     * 候选清单只给路由线索，不给知识包。
     *
     * 十几位专家的知识包加起来几十万字，全塞进去既超上下文又没用 —— 选谁靠的是
     * 「这句话像不像它管的事」，不是「它内部有多少张表单」。
     *
     * @param  array<int, AiExpert>  $experts
     * @return array<int, array<string, mixed>>
     */
    private function describe(array $experts): array
    {
        return array_map(static function (AiExpert $expert): array {
            $hints = is_array($expert->routing_hints_json) ? $expert->routing_hints_json : [];

            return array_filter([
                'code' => $expert->code,
                'name' => $expert->name,
                'description' => $expert->description,
                'domain' => $expert->domain,
                'keywords' => $hints['keywords'] ?? [],
                'scenarios' => $hints['scenarios'] ?? [],
                'not_for' => $hints['not_for'] ?? [],
                'system_types' => $hints['system_types'] ?? [],
            ], static fn ($v): bool => $v !== null && $v !== [] && $v !== '');
        }, $experts);
    }

    /** @return array{expert_code: null, expert_id: null, expert_name: null, confidence: float, reason: string, system_type: null} */
    private function miss(string $reason): array
    {
        return [
            'expert_code' => null,
            'expert_id' => null,
            'expert_name' => null,
            'confidence' => 0.0,
            'reason' => $reason,
            'system_type' => null,
        ];
    }

    private function confidence(mixed $raw): float
    {
        if (! is_numeric($raw)) {
            return 0.0;
        }

        // 模型有时给 85 而不是 0.85
        $value = (float) $raw;

        if ($value > 1.0) {
            $value /= 100;
        }

        return round(max(0.0, min(1.0, $value)), 2);
    }

    private function text(mixed $raw): string
    {
        return is_string($raw) ? trim($raw) : '';
    }
}
