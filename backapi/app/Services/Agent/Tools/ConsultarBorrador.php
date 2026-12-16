<?php

namespace App\Services\Agent\Tools;

use App\Models\AgentDraft;
use App\Services\Agent\ToolContext;
use Illuminate\Support\Facades\Gate;

/**
 * tool: consultar_borrador
 * Lee un borrador ajeno SÓLO si pertenece al usuario autenticado
 * (ownership resuelto en servidor, nunca declarado por el LLM).
 * Aplica expiración perezosa del TTL.
 */
class ConsultarBorrador implements Tool
{
    public function name(): string
    {
        return 'consultar_borrador';
    }

    public function description(): string
    {
        return 'Devuelve el detalle de un borrador de venta previamente preparado (cliente, ítems, '
            . 'importes, estado y vencimiento). Requiere draft_id. Sólo podés ver borradores '
            . 'creados por el usuario actual.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'draft_id' => [
                    'type'        => 'integer',
                    'description' => 'ID del borrador (draft_id devuelto por preparar_borrador).',
                ],
            ],
            'required'   => ['draft_id'],
        ];
    }

    public function rules(): array
    {
        return [
            'draft_id' => 'required|integer|exists:agent_drafts,id',
        ];
    }

    public function execute(array $args, ToolContext $context): array
    {
        // Ownership estricto (AgentDraftPolicy): borrador ajeno → no encontrado
        // (sin filtrar existence).
        $draft = AgentDraft::with('items')->find($args['draft_id']);

        if (! $draft || ! Gate::forUser($context->user)->allows('view', $draft)) {
            return ['ok' => false, 'error' => 'Borrador no encontrado.'];
        }

        $draft->expireIfDue();

        return [
            'ok'            => true,
            'draft_id'      => (int) $draft->id,
            'status'        => $draft->status,
            'customer_name' => $draft->client_name,
            'customer_type' => $draft->client_type,
            'payment_method' => $draft->payment_method,
            'items'         => $draft->items->map(fn ($i) => [
                'product_id'   => $i->product_id,
                'product_name' => $i->product_name,
                'quantity'     => $i->quantity,
                'unit_price'   => $i->unit_price,
                'total_price'  => $i->total_price,
            ])->values()->all(),
            'subtotal'      => $draft->subtotal,
            'tax_rate'      => $draft->tax_rate,
            'tax_amount'    => $draft->tax_amount,
            'total'         => $draft->total,
            'expires_at'    => $draft->expires_at?->toIso8601String(),
            'confirmed_invoice_id' => $draft->confirmed_invoice_id,
            'nota'          => $draft->status === AgentDraft::STATUS_PENDING
                ? 'Borrador pendiente de confirmación por el usuario.'
                : ($draft->status === AgentDraft::STATUS_EXPIRED
                    ? 'Borrador vencido: prepará uno nuevo.'
                    : null),
        ];
    }
}
