<?php

namespace App\Models;

use App\Domain\Generation\Stage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiGenMessage extends Model
{
    protected $table = 'ai_gen_messages';

    protected $fillable = [
        'session_id',
        'stage',
        'role',
        'kind',
        'is_conversation',
        'content',
        'reasoning_content',
        'token_usage',
        'model',
        'blueprint_id',
        'selection_json',
        'ops_json',
        'payload_json',
        'proposal_id',
        'repair_of_id',
        'repair_round',
    ];

    protected $casts = [
        'session_id' => 'integer',
        'stage' => Stage::class,
        'is_conversation' => 'boolean',
        'token_usage' => 'array',
        'blueprint_id' => 'integer',
        'selection_json' => 'array',
        'ops_json' => 'array',
        'payload_json' => 'array',
        'proposal_id' => 'integer',
        'repair_of_id' => 'integer',
        'repair_round' => 'integer',
    ];

    /** 思维链体积大且可能泄露提示词，永不进入 API 响应 */
    protected $hidden = ['reasoning_content'];

    public function session(): BelongsTo
    {
        return $this->belongsTo(AiGenSession::class, 'session_id');
    }
}
