<?php

namespace App\Services\Agent\Tools;

use App\Models\Client;
use App\Services\Agent\ToolContext;

/**
 * tool: buscar_cliente
 * Réplica la búsqueda de ClientController::index (name/email/phone LIKE,
 * sólo activos), acotada a 5 resultados y con campos mínimos.
 * No existe campo de documento/CUIT en clients (ver auditoría §3.1).
 */
class BuscarCliente implements Tool
{
    public function name(): string
    {
        return 'buscar_cliente';
    }

    public function description(): string
    {
        return 'Busca clientes por nombre, teléfono o email. Devuelve máximo 5 resultados '
            . 'con id, nombre, teléfono, email y tipo (regular|distribuidor). '
            . 'Úsala cuando el usuario mencione un cliente o necesite identificarlo.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'consulta' => [
                    'type'        => 'string',
                    'description' => 'Texto a buscar (nombre, teléfono o email del cliente).',
                ],
            ],
            'required'   => ['consulta'],
        ];
    }

    public function rules(): array
    {
        return [
            'consulta' => 'required|string|min:1|max:200',
        ];
    }

    public function execute(array $args, ToolContext $context): array
    {
        $search = trim($args['consulta']);

        $clients = Client::query()
            ->where('active', true)
            ->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%");
            })
            ->orderBy('name')
            ->limit(5)
            ->get(['id', 'name', 'phone', 'email', 'type']);

        $results = $clients->map(fn (Client $c) => [
            'id'       => (int) $c->id,
            'name'     => (string) $c->name,
            'phone'    => $c->phone,
            'email'    => $c->email,
            'type'     => (string) $c->type,
        ])->values()->all();

        return [
            'ok'       => true,
            'total'    => count($results),
            'clientes' => $results,
            // Guiño al modelo: si hay varios, que pida aclaración.
            'nota'     => count($results) > 1
                ? 'Hay varias coincidencias: pedile al usuario que aclare cuál antes de continuar.'
                : null,
        ];
    }
}
