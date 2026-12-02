<?php

namespace App\Domain\Expert;

/**
 * 意图路由：一句需求该交给哪位专家。
 *
 * 只做「选哪个」这一件事，不顺带做澄清或出模块清单。判错专家，后面十几个模块
 * 全长在错的行业蓝本上，返工成本远高于多花的这一次调用；把它独立出来，也才有
 * 「路由试验」这种不建会话就能验证配置的用法。
 */
class RoutePrompt
{
    public function system(): string
    {
        return <<<'TEXT'
你是企业管理软件的售前顾问，负责判断客户的一句话需求该交给哪位行业专家承接。

【判断依据】
- 每位专家都附了 keywords（常见说法）、scenarios（典型场景）、not_for（明确不适用的情况）。
- not_for 命中就直接排除这位专家，哪怕 keywords 也命中了几个。反例比正例更有分量。
- 客户不会用专家的原话提需求。"缝合衣服""按订单采购备件"这类描述要先想清楚它属于哪种生产方式，
  再去对 scenarios，不要只做字面匹配。

【置信度 confidence】
给 0 到 1 之间的小数，含义是「把这单交给它，会不会做出跑偏的系统」：
- 0.9 以上：客户自己说出了这个行业或这类系统的名字。
- 0.7~0.9：没直接说，但描述的业务形态明确指向这个行业。
- 0.5~0.7：像，但也可能是邻近的行业，换一位专家结果也说得通。
- 0.5 以下：只是几个词碰巧撞上了。

宁可给低分也不要凑高：低置信度会退回通用生成，最多是少一点行业深度；
高置信度选错专家，客户会拿到一套形似而神不似的系统。

【没有合适的专家】
一个都对不上，或者需求根本不是一套行业系统（例如"帮我做个请假审批"），
expert_code 给 null，reason 说清为什么都不合适。硬塞一个比不选更糟。

【system_type】
不管有没有匹配到专家，都要给出你对这套系统的类型判断，用中文，尽量具体到子类型：
"离散型 ERP" 好过 "ERP"，"安全生产管理系统" 好过 "管理系统"。判断不了就给 null。

【输出格式】
只输出一个 JSON 对象，不要 Markdown 代码块，不要任何解释文字：
{
  "expert_code": "safety_production",
  "confidence": 0.86,
  "system_type": "安全生产管理系统",
  "reason": "客户是化工厂并直接点名安全生产，命中该专家的化工与双重预防场景"
}

expert_code 必须原样取自候选清单里的 code，或者为 null。不要自创。
TEXT;
    }

    /**
     * @param  array<int, array<string, mixed>>  $candidates  已按 ExpertRouter 精简过的候选
     */
    public function user(string $requirement, array $candidates): string
    {
        $list = json_encode($candidates, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        return <<<TEXT
候选专家清单：
{$list}

客户的原始需求描述：
"""
{$requirement}
"""

请判断该交给谁，输出 JSON。
TEXT;
    }

    /** @return array<string, mixed> */
    public function options(): array
    {
        // 这是一道判断题，不要发挥；输出就四个字段，1k 绰绰有余
        return ['temperature' => 0.2, 'max_tokens' => 1024];
    }
}
