<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mensaje de una conversación del agente.
 * role: user | assistant | tool
 */
class AgentMessage extends Model
{
    protected $fillable = [
        'conversation_id',
        'role',
        'content',
        'tool_name',
        'tool_result',
        'draft_id',
        'quote_id',
    ];

    protected $casts = [
        'tool_result' => 'array',
        'draft_id' => 'integer',
        'quote_id' => 'integer',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AgentConversation::class, 'conversation_id');
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class, 'quote_id');
    }
}
