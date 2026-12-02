<?php

namespace App\Models;

use App\Domain\Generation\Stage;
use Illuminate\Database\Eloquent\Model;

class AiPromptTemplate extends Model
{
    protected $table = 'ai_prompt_templates';

    protected $fillable = [
        'code',
        'stage',
        'version',
        'name',
        'system_prompt',
        'user_prompt_tpl',
        'json_schema',
        'model',
        'use_reasoner',
        'is_active',
    ];

    protected $casts = [
        'stage' => Stage::class,
        'version' => 'integer',
        'json_schema' => 'array',
        'use_reasoner' => 'boolean',
        'is_active' => 'boolean',
    ];

    /** 取某阶段当前生效的最高版本提示词；找不到则由调用方回退到代码内置默认值 */
    public static function activeFor(Stage $stage): ?self
    {
        return static::query()
            ->where('stage', $stage->value)
            ->where('is_active', true)
            ->orderByDesc('version')
            ->first();
    }
}
