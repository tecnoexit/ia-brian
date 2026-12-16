<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Auditoría de acciones del agente (tools ejecutados, denegaciones,
 * errores y — FASE 5 — confirmaciones de borradores).
 * Solo registra acción/argumentos/estado: nunca prompts ni respuestas.
 */
class AgentActionLog extends Model
{
    public $timestamps = false;

    public const CREATED_AT = 'created_at';

    protected $fillable = [
        'user_id',
        'conversation_id',
        'action',
        'args',
        'status',
        'draft_id',
        'invoice_id',
        'quote_id',
        'created_at',
    ];

    protected $casts = [
        'args' => 'array',
        'created_at' => 'datetime',
        'draft_id' => 'integer',
        'invoice_id' => 'integer',
        'quote_id' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AgentConversation::class, 'conversation_id');
    }
}
