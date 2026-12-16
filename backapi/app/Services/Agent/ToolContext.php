<?php

namespace App\Services\Agent;

use App\Models\User;

/**
 * Contexto de ejecución de una herramienta: el usuario autenticado que
 * invocó al agente y la conversación en curso. Todos los permisos y
 * filtros (roles, propiedad de borradores) se resuelven con estos datos
 * del LADO DEL SERVIDOR: nunca se confía en lo que el LLM declare.
 */
class ToolContext
{
    public function __construct(
        public readonly User $user,
        public readonly ?int $conversationId = null,
    ) {
    }

    /**
     * El cliente pasado es distribuidor (para fórmulas de precio).
     */
    public static function isDistribuidor(?string $clientType): bool
    {
        return $clientType === 'distribuidor';
    }
}
