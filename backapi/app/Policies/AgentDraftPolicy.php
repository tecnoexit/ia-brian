<?php

namespace App\Policies;

use App\Models\AgentDraft;
use App\Models\User;

/**
 * FASE 7 — Ownership de borradores del agente.
 *
 * Un borrador sólo existe para su dueño: negar equivale a "no encontrado"
 * en los endpoints (404 sin filtrar si el id existe).
 */
class AgentDraftPolicy
{
    public function view(User $user, AgentDraft $draft): bool
    {
        return (int) $user->id === (int) $draft->user_id;
    }

    /**
     * Confirmar (facturar) un borrador: misma regla de ownership.
     * El rol habilitado (admin|vendedor) se valida en la ruta/controller.
     */
    public function confirm(User $user, AgentDraft $draft): bool
    {
        return $this->view($user, $draft);
    }
}
