<?php

namespace App\Services\Agent\Tools;

use App\Models\Client;
use App\Models\Product;
use App\Models\Quote;
use App\Services\Agent\ToolContext;
use App\Services\PricingService;
use App\Services\QuoteService;
use Illuminate\Support\Facades\DB;

/**
 * tool: crear_presupuesto (FASE 9)
 *
 * Crea un PRESUPUESTO real (quotes + quote_items) a partir de un pedido
 * informal ya resuelto y confirmado por el vendedor en la conversación.
 *
 * Garantías:
 *  - Cliente y usuario autenticado resueltos en el servidor.
 *  - Precios/importes calculados con PricingService (se ignoran importes
 *    que intente inyectar el LLM).
 *  - Validación de cantidades/productos/clientes activos.
 *  - Se crea con QuoteService (mismo camino que el formulario manual).
 *  - NO crea facturas, NO modifica stock ni cuenta corriente: un
 *    presupuesto es editable/eliminable desde la interfaz de Presupuestos.
 */
class CrearPresupuesto implements Tool
{
    public function __construct(
        private readonly PricingService $pricing,
        private readonly QuoteService $quotes,
    ) {
    }

    public function name(): string
    {
        return 'crear_presupuesto';
    }

    public function description(): string
    {
        return 'Crea un PRESUPUESTO (no una factura) para un cliente ya confirmado por el usuario, con '
            . 'los productos ya resueltos. Los precios y totales los calcula el servidor: pasá sólo '
            . 'customer_id e items: [{product_id, quantity}]. Opcionales: tax_rate (PORCENTAJE, '
            . 'ej. 21; default 0), payment_method (efectivo|transferencia|cheque|credito; default '
            . 'efectivo) y notes. Usala SOLO cuando el usuario confirmó el cliente y el listado de '
            . 'productos. Devuelve quote_id para que pueda revisarlo en Presupuestos.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'customer_id'    => [
                    'type'        => 'integer',
                    'description' => 'ID del cliente confirmado por el usuario.',
                ],
                'items'          => [
                    'type'        => 'array',
                    'description' => 'Ítems resueltos del presupuesto (productos existentes del catálogo).',
                    'items'       => [
                        'type'       => 'object',
                        'properties' => [
                            'product_id' => ['type' => 'integer'],
                            'quantity'   => ['type' => 'integer', 'minimum' => 1],
                        ],
                        'required' => ['product_id', 'quantity'],
                    ],
                ],
                'tax_rate'       => [
                    'type'        => 'number',
                    'description' => 'Porcentaje de IVA del presupuesto (default 0, igual que el formulario).',
                ],
                'payment_method' => [
                    'type'        => 'string',
                    'enum'        => ['efectivo', 'transferencia', 'cheque', 'credito'],
                    'description' => 'Forma de pago (default efectivo).',
                ],
                'notes'          => [
                    'type'        => 'string',
                    'description' => 'Observaciones opcionales para el presupuesto.',
                ],
            ],
            'required'   => ['customer_id', 'items'],
        ];
    }

    public function rules(): array
    {
        return [
            'customer_id'        => 'required|integer|exists:clients,id',
            'items'              => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity'   => 'required|integer|min:1|max:1000000',
            'tax_rate'           => 'sometimes|nullable|numeric|min:0|max:100',
            'payment_method'     => 'sometimes|nullable|in:efectivo,transferencia,cheque,credito',
            'notes'              => 'sometimes|nullable|string|max:500',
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
        $notes = isset($args['notes']) && trim((string) $args['notes']) !== ''
            ? trim((string) $args['notes'])
            : null;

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

            // D2: advertir si supera stock, sin bloquear.
            if ($quantity > (int) $product->stock) {
                $stockWarnings[] = "{$product->name}: se piden {$quantity} y hay "
                    . (int) $product->stock . ' en stock.';
            }
        }

        $totals = $this->pricing->totals($items, $taxRate);

        // Transacción: presupuesto + ítems como unidad atómica (mismo camino
        // que el formulario manual a través de QuoteService).
        /** @var Quote $quote */
        $quote = DB::transaction(function () use ($context, $client, $items, $taxRate, $paymentMethod, $notes) {
            return $this->quotes->createForAgent(
                $context->user,
                $client,
                $items,
                $taxRate,
                $paymentMethod,
                $notes
            );
        });

        return [
            'ok'             => true,
            'quote_id'       => (int) $quote->id,
            'status'         => $quote->estado,
            'customer_id'    => (int) $client->id,
            'customer_name'  => (string) $client->name,
            'customer_type'  => (string) $client->type,
            'payment_method' => $quote->payment_method,
            'items'          => $quote->items->map(fn ($i) => [
                'product_id'   => $i->product_id,
                'product_name' => $i->product_name,
                'product_code' => $i->product_code,
                'quantity'     => $i->quantity,
                'unit_price'   => (float) $i->unit_price,
                'total_price'  => (float) $i->total_price,
            ])->values()->all(),
            'items_count'    => $quote->items->count(),
            'stock_warnings' => $stockWarnings,
            'subtotal'       => $totals['subtotal'],
            'tax_rate'       => (float) $quote->tax_rate,
            'tax_amount'     => (float) $quote->tax_amount,
            'total'          => (float) $quote->total,
            'valid_until'    => $quote->valid_until?->toDateString(),
            'tax_rate_note'  => $taxRateNote,
            'nota'           => 'Presupuesto creado (no es una factura). El vendedor puede revisarlo, '
                . 'editarlo o generarlo como factura desde la sección Presupuestos.',
        ];
    }
}
