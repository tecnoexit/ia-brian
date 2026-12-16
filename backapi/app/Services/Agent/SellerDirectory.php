<?php

namespace App\Services\Agent;

use App\Models\User;

/**
 * FASE 9 — Lista de usuarios a los que un admin puede asignar un
 * presupuesto (vendedores y administradores, mismo criterio que el
 * formulario manual de Presupuestos). Nunca expone email/contraseña.
 */
class SellerDirectory
{
    /**
     * @return array<int, array{id:int,name:string,role:string,role_label:string,actual:bool}>
     */
    public function options(User $actor): array
    {
        return User::query()
            ->whereIn('role', ['admin', 'vendedor'])
            ->get(['id', 'name', 'role'])
            ->map(fn (User $u) => [
                'id'         => (int) $u->id,
                'name'       => (string) $u->name,
                'role'       => (string) $u->role,
                'role_label' => $u->role === 'admin' ? 'Administrador' : 'Vendedor',
                'actual'     => (int) $u->id === (int) $actor->id,
            ])
            ->sortBy(fn (array $row) => ($row['actual'] ? '0' : '1') . mb_strtolower($row['name']))
            ->values()
            ->all();
    }
}
