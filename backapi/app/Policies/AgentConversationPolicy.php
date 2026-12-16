<?php

namespace App\Policies;

use App\Models\AgentConversation;
use App\Models\User;

/**
 * FASE 7 — Ownership de conversaciones del agente: cada usuario sólo
 * puede ver/reabrir sus propias conversaciones.
 */
class AgentConversationPolicy
{
    public function view(User $user, AgentConversation $conversation): bool
    {
        return (int) $user->id === (int) $conversation->user_id;
    }
}
