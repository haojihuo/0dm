<?php

/*
 * 模型供应商开关：AI_PROVIDER=deepseek | zhipu
 *
 * 两家都是 OpenAI 兼容协议，走同一个客户端；差别只在地址、模型名和几个请求参数，
 * 全部收在这里。切换只需改 .env，不动代码：
 *
 *   AI_PROVIDER=zhipu
 *   ZHIPU_API_KEY=xxxx
 *
 * 切完跑一遍 `php artisan ai:provider-check` 确认通了。
 */
$provider = strtolower(trim((string) env('AI_PROVIDER', 'deepseek')));

if (! in_array($provider, ['deepseek', 'zhipu'], true)) {
    $provider = 'deepseek';
}

$byProvider = [
    'deepseek' => [
        'label' => 'DeepSeek',
        'api_key' => (string) env('DEEPSEEK_API_KEY', ''),
        'base_url' => rtrim((string) env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'), '/'),
        // 官方地址是 https://api.deepseek.com/v1/chat/completions
        'api_prefix' => 'v1',
        /*
        | chat     — 字段生成等高频重复任务，便宜
        | reasoner — 目录树规划 / 跨表单关联推理，调用少但需要推理
        */
        'model' => (string) env('DEEPSEEK_MODEL', 'deepseek-chat'),
        'reasoner_model' => (string) env('DEEPSEEK_REASONER_MODEL', 'deepseek-reasoner'),
        /*
        | agent — 问数 Agent：思考模式 + 工具调用，必须是支持「思考中调工具」的型号。
        |         V4 起思考是请求参数（thinking / reasoning_effort），不再是单独的模型名；
        |         旧名 deepseek-reasoner 官方已宣布下线，这里默认 V4-Flash，模型名不存在时客户端自动退回 reasoner_model。
        */
        'agent_model' => (string) env('DEEPSEEK_AGENT_MODEL', 'deepseek-v4-flash'),
        'agent_fallback_model' => (string) env('DEEPSEEK_AGENT_FALLBACK_MODEL', env('DEEPSEEK_REASONER_MODEL', 'deepseek-reasoner')),
    ],
    'zhipu' => [
        'label' => '智谱',
        'api_key' => (string) env('ZHIPU_API_KEY', ''),
        // 智谱的 OpenAI 兼容地址：https://open.bigmodel.cn/api/paas/v4/chat/completions，没有 /v1
        'base_url' => rtrim((string) env('ZHIPU_BASE_URL', 'https://open.bigmodel.cn/api/paas/v4'), '/'),
        'api_prefix' => '',
        /*
        | glm-4.6 是当前旗舰（带深度思考，可按请求关闭）；量大的字段生成可换 glm-4.5-air 省钱。
        | reasoner 一档开启智谱的 thinking；日常一档关闭 thinking 走提示词里的 thinking 键。
        */
        'model' => (string) env('ZHIPU_MODEL', 'glm-4.6'),
        'reasoner_model' => (string) env('ZHIPU_REASONER_MODEL', 'glm-4.6'),
        'agent_model' => (string) env('ZHIPU_AGENT_MODEL', 'glm-4.6'),
        'agent_fallback_model' => (string) env('ZHIPU_AGENT_FALLBACK_MODEL', 'glm-4.6'),
    ],
];

return [

    'provider' => $provider,

    ...$byProvider[$provider],

    /*
     * 问数 Agent 的思考档位。
     *  - agent_thinking：开服务端深度思考（reasoning_content 逐字推给前端）
     *  - agent_reasoning_effort：low / high / max，对话默认 high，生成报告时代码里会提到 max
     *  - agent_max_tokens：单次回复上限（含思维链）
     */
    'agent_thinking' => filter_var(env('AI_AGENT_THINKING', true), FILTER_VALIDATE_BOOL),
    'agent_reasoning_effort' => (string) env('AI_AGENT_REASONING_EFFORT', 'high'),
    'agent_max_tokens' => (int) env('AI_AGENT_MAX_TOKENS', 8192),
    /*
     * 快慢双模：简单查数 / 看明细 / 闲聊这类问题默认不开服务端思考（2～5 秒出结果）。
     * 发现快档选表选错变多时，把这项设成 true 让快档也开低档思考。
     */
    'agent_fast_thinking' => filter_var(env('AI_AGENT_FAST_THINKING', false), FILTER_VALIDATE_BOOL),

    /*
     * AI 问数 SSE 垫片：域名前有 CDN / 代理在攒响应时，开头与每次心跳额外发这么多字节的 SSE 注释，
     * 把缓冲冲出去让前端能看到逐步输出。0 = 不垫。
     */
    'sse_padding_bytes' => (int) env('AI_SSE_PADDING_BYTES', 0),

    // AI 问数：每人每天最多提问次数（0 = 不限）
    'insight_daily_turns' => (int) env('AI_INSIGHT_DAILY_TURNS', 200),

    'timeout' => (int) env('DEEPSEEK_TIMEOUT', 120),
    'connect_timeout' => (int) env('DEEPSEEK_CONNECT_TIMEOUT', 10),
    // 流式调用从发出请求到模型吐出第一个字的上限。服务端排队时只发 keep-alive，
    // 没有这条上限一次调用能空等到任务超时
    'first_token_timeout' => (int) env('DEEPSEEK_FIRST_TOKEN_TIMEOUT', 180),

    /*
     * 每次模型调用前重新起算的 PHP 执行时限（秒）。
     *
     * PHP 默认的 max_execution_time 是按网页请求定的（30~60 秒），而生成一套
     * 90 张表单的系统，字段那一步就要十几分钟。这个值只要盖得住「一次调用 +
     * 重试」即可，不用设成 0 —— 真卡住了还是该死。
     */
    'request_time_limit' => (int) env('DEEPSEEK_REQUEST_TIME_LIMIT', 600),
    'max_tokens' => (int) env('DEEPSEEK_MAX_TOKENS', 8192),
    'temperature' => (float) env('DEEPSEEK_TEMPERATURE', 0.2),

    // 传输层重试（超时 / 5xx / 429），与「校验失败回灌修正」是两件不同的事
    'max_attempts' => (int) env('DEEPSEEK_MAX_ATTEMPTS', 3),

    // 校验失败后把 validator 错误回灌给模型要求修正的最大轮数
    'max_repair_rounds' => (int) env('DEEPSEEK_MAX_REPAIR_ROUNDS', 2),

    /*
     * 并发调用数。
     *
     * 从 4 提到 6：专家驱动时一套系统有 50~60 张表单，按 4 并发要跑十几分钟，
     * 用户大概率以为卡死了。再往上就开始撞 DeepSeek 的限流，得不偿失。
     */
    'fields_concurrency' => (int) env('AI_FIELDS_CONCURRENCY', 6),

    // 单会话累计 token 预算，0 = 不限制（防失控上限，与套餐无关）
    'session_token_budget' => (int) env('AI_SESSION_TOKEN_BUDGET', 2000000),

    /*
     * AI 额度计费（套餐 plan_quotas.ai_traffic_quota = 每月 AI 额度点数）。
     *
     * 1 点 = 1,000 token，按模型加权（multipliers 正则 → 系数，没命中按 1）。所有 LLM 调用都经
     * DeepSeekClient 落到 ai_usage_ledger（账本是唯一事实源），按自然月汇总与套餐额度比对：
     *   - 平台企业 / unlimited → 不限；
     *   - 额度 0 → 该套餐不含 AI，花钱的写操作 403 AI_NOT_IN_PLAN；
     *   - 用完 → 409 AI_QUOTA_EXCEEDED（带 used / limit / resets_at）。
     * GET 一律放行；套餐服务不可达时放行并记日志（不能因为查不到额度就把 AI 全停）。
     */
    'quota' => [
        'enforce' => filter_var(env('AI_QUOTA_ENFORCE', true), FILTER_VALIDATE_BOOL),
        'tokens_per_point' => max(1, (int) env('AI_QUOTA_TOKENS_PER_POINT', 1000)),
        // 命中上下文缓存的 prompt token 按这个比例计（DeepSeek 缓存命中约 1/10 价；问数一轮 70% 以上是缓存命中）
        'cache_hit_weight' => (float) env('AI_QUOTA_CACHE_HIT_WEIGHT', 0.25),
        // 模型名正则 → 点数系数；思考 / 推理模型贵，配置里改，不写死
        'multipliers' => [
            '/reasoner/i' => (float) env('AI_QUOTA_MULT_REASONER', 4.0),
            '/^deepseek-v4-pro/i' => (float) env('AI_QUOTA_MULT_PRO', 2.0),
            '/^glm-.*-(plus|air)/i' => 1.5,
            // 写死系统用的常开思考模型（经 POST /internal/usage 回报）：glm-5.3 / kimi-k3 / qwen3.8-max / doubao pro；flash 系按 1
            '/^(glm-5\.\d+(?!-flash)|kimi-k3|kimi-k2\.\d+-code(?!-highspeed)|qwen3\.\d+-max|doubao-seed-\d+-\d+-pro)/i' => (float) env('AI_QUOTA_MULT_THINKING', 2.0),
        ],
        // 动作开始前要求的最低余额（点）：避免一次生成跑到一半被掐断；进行中允许软超
        'min_points' => [
            'pipeline' => (float) env('AI_QUOTA_MIN_PIPELINE', 20),
            'demo' => (float) env('AI_QUOTA_MIN_DEMO', 5),
            'report' => (float) env('AI_QUOTA_MIN_REPORT', 5),
            'expert' => (float) env('AI_QUOTA_MIN_EXPERT', 5),
            'tool' => (float) env('AI_QUOTA_MIN_TOOL', 1),
        ],
        // 套餐额度缓存（秒）；平台改了套餐最多这么久生效
        'limit_cache_ttl' => (int) env('AI_QUOTA_LIMIT_CACHE_TTL', 300),
        // 80% 预警线
        'warn_percent' => 80,
    ],

];
