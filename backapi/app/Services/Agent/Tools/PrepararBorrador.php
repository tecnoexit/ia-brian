<?php

namespace App\Services\Agent\Tools;

use App\Models\AgentDraft;
use App\Models\AgentDraftItem;
use App\Models\Client;
use App\Models\Product;
use App\Services\Agent\ToolContext;
use App\Services\PricingService;
use Illuminate\Support\Facades\DB;

/**
 * tool: preparar_borrador
 * Persiste un borrador de venta (agent_drafts) calculado por el servidor.
 * NO es una factura: el usuario debe confirmarla explícitamente (FASE 5).
 * Transacción + snapshot + TTL + ownership (user_id = usuario autenticado).
 */
class PrepararBorrador implements Tool
{
    public function __construct(private readonly PricingService $pricing)
    {
    }

    public function name(): string
    {
        return 'preparar_borrador';
    }

    public function description(): string
    {
        return 'Guarda un borrador de venta con los precios vigentes calculados por el servidor y '
            . 'devuelve su draft_id para que el usuario lo revise y confirme en la interfaz. '
            . 'NO crea facturas ni modifica stock. Requiere customer_id e items: '
            . '[{product_id, quantity}]. Opcionales: tax_rate (default 0) y payment_method '
            . '(efectivo|transferencia|cheque|credito, default efectivo). '
            . 'Usá consultar_borrador para verlo después.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'customer_id'   => [
                    'type'        => 'integer',
                    'description' => 'ID del cliente (obligatorio).',
                ],
                'items'         => [
                    'type'        => 'array',
                    'description' => 'Ítems de la venta.',
                    'items'       => [
                        'type'       => 'object',
                        'properties' => [
                            'product_id' => ['type' => 'integer'],
                            'quantity'   => ['type' => 'integer', 'minimum' => 1],
                        ],
                        'required' => ['product_id', 'quantity'],
                    ],
                ],
                'tax_rate'      => [
                    'type'        => 'number',
                    'description' => 'Porcentaje de IVA (default 0).',
                ],
                'payment_method' => [
                    'type'        => 'string',
                    'enum'        => ['efectivo', 'transferencia', 'cheque', 'credito'],
                    'description' => 'Medio de pago (default efectivo).',
                ],
            ],
            'required'   => ['customer_id', 'items'],
        ];
    }

    public function rules(): array
    {
        return [
            'customer_id'            => 'required|integer|exists:clients,id',
            'items'                  => 'required|array|min:1|max:100',
            'items.*.product_id'     => 'required|integer|exists:products,id',
            'items.*.quantity'       => 'required|integer|min:1|max:1000000',
            'tax_rate'               => 'sometimes|nullable|numeric|min:0|max:100',
            'payment_method'         => 'sometimes|nullable|in:efectivo,transferencia,cheque,credito',
        ];
    }

    public function execute(array $args, ToolContext $context): array
    {
        /** @var Client $client */
        $client = Client::findOrFail($args['customer_id']);

        if (! $client->active) {
            return ['ok' => false, 'error' => 'El cliente está inactivo. Elegí otro cliente activo.'];
        }

        $isDistribuidor = $client->isDistribuidor();
        [$taxRate, $taxRateNote] = $this->pricing->normalizeTaxRate((float) ($args['tax_rate'] ?? 0));
        $paymentMethod = $args['payment_method'] ?? 'efectivo';

        $items = [];
        $stockWarnings = [];

        foreach ($args['items'] as $raw) {
            /** @var Product $product */
            $product = Product::with('currency')->findOrFail($raw['product_id']);
            $quantity = (int) $raw['quantity'];

            $breakdown = $this->pricing->itemPriceBreakdown($product, $isDistribuidor);

            $items[] = [
                'product_id'           => (int) $product->id,
                'product_name'         => (string) $product->name,
                'product_code'         => $product->code,
                'quantity'             => $quantity,
                'base_unit_price'      => $breakdown['base_unit_price'],
                'price_adjust_percent' => $breakdown['price_adjust_percent'],
                'unit_price'           => $breakdown['unit_price'],
                'total_price'          => $this->pricing->round2($quantity * $breakdown['unit_price']),
            ];

            if ($quantity > (int) $product->stock) {
                $stockWarnings[] = "{$product->name}: se piden {$quantity} y hay "
                    . (int) $product->stock . ' en stock.';
            }
        }

        $totals = $this->pricing->totals($items, $taxRate);
        $ttlHours = max(1, (int) config('agent.draft_ttl_hours', 24));

        // Transacción: borrador + ítems como unidad atómica.
        $draft = DB::transaction(function () use ($args, $client, $items, $totals, $paymentMethod, $taxRate, $ttlHours, $context) {
            $draft = AgentDraft::create([
                'user_id'         => $context->user->id,
                'conversation_id' => $context->conversationId,
                'client_id'       => $client->id,
                'client_name'     => $client->name,
                'client_type'     => $client->type,
                'payment_method'  => $paymentMethod,
                'tax_rate'        => $taxRate,
                'subtotal'        => $totals['subtotal'],
                'tax_amount'      => $totals['tax_amount'],
                'total'           => $totals['total'],
                'status'          => AgentDraft::STATUS_PENDING,
                'expires_at'      => now()->addHours($ttlHours),
            ]);

            foreach ($items as $item) {
                AgentDraftItem::create($item + ['draft_id' => $draft->id]);
            }

            return $draft;
        });

        return [
            'ok'              => true,
            'draft_id'        => (int) $draft->id,
            'status'          => $draft->status,
            'customer_name'   => $draft->client_name,
            'items_count'     => count($items),
            'subtotal'        => $draft->subtotal,
            'tax_rate'        => $draft->tax_rate,
            'tax_amount'      => $draft->tax_amount,
            'total'           => $draft->total,
            'stock_warnings'  => $stockWarnings,
            'expires_at'      => $draft->expires_at->toIso8601String(),
            'tax_rate_note'   => $taxRateNote,
            'nota'            => 'Borrador guardado. El usuario debe revisarlo y confirmarlo en la '
                . 'interfaz para facturar: tú no podés confirmar ventas.',
        ];
    }
}
