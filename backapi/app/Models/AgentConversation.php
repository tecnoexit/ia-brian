<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Conversación del asistente IA. Siempre pertenece al usuario
 * autenticado que la inició (control de propiedad en el orquestador).
 */
class AgentConversation extends Model
{
    protected $fillable = ['user_id', 'title'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AgentMessage::class, 'conversation_id')->orderBy('id');
    }

    /** Últimos mensajes de texto (sin tool) para armar el contexto del LLM. */
    public function recentTextMessages(int $limit = 10): \Illuminate\Database\Eloquent\Collection
    {
        // Ojo: NO usar $this->messages() acá (esa relación ya ordena ASC por
        // id y una segunda cláusula DESC no la invertiría porque id es único).
        return AgentMessage::query()
            ->where('conversation_id', $this->id)
            ->whereIn('role', ['user', 'assistant'])
            ->whereNotNull('content')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }
}
