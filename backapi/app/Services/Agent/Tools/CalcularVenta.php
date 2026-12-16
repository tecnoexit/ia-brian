<?php

namespace App\Services\Agent\Tools;

use App\Models\Client;
use App\Models\Product;
use App\Services\Agent\ToolContext;
use App\Services\PricingService;

/**
 * tool: calcular_venta
 * Calcula los importes de una venta (subtotal, IVA, total) con
 * PricingService — el LLM sólo aporta product_id y cantidad; JAMÁS
 * importes. Valida cantidades (entero ≥ 1) y productos existentes.
 * No persiste nada: para guardar está preparar_borrador.
 */
class CalcularVenta implements Tool
{
    public function __construct(private readonly PricingService $pricing)
    {
    }

    public function name(): string
    {
        return 'calcular_venta';
    }

    public function description(): string
    {
        return 'Calcula los importes de una venta (unit_price de cada producto, subtotal, IVA y '
            . 'total) con los precios vigentes del servidor. No guarda nada. Requiere customer_id '
            . 'e items: [{product_id, quantity}]. Opcional: tax_rate (porcentaje, default 0). '
            . 'Devuelve también advertencias de stock.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'customer_id' => [
                    'type'        => 'integer',
                    'description' => 'ID del cliente (obligatorio: define precios y tipo).',
                ],
                'items'       => [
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
                'tax_rate'    => [
                    'type'        => 'number',
                    'description' => 'Porcentaje de IVA del documento (default 0, igual que el formulario).',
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
        ];
    }

    public function execute(array $args, ToolContext $context): array
    {
        /** @var Client $client */
        $client = Client::findOrFail($args['customer_id']);
        $isDistribuidor = $client->isDistribuidor();
        [$taxRate, $taxRateNote] = $this->pricing->normalizeTaxRate((float) ($args['tax_rate'] ?? 0));

        $items = [];
        $stockWarnings = [];

        foreach ($args['items'] as $raw) {
            /** @var Product $product */
            $product = Product::with('currency')->findOrFail($raw['product_id']);
            $quantity = (int) $raw['quantity'];

            $breakdown = $this->pricing->itemPriceBreakdown($product, $isDistribuidor);
            $lineTotal = $this->pricing->round2($quantity * $breakdown['unit_price']);

            $items[] = [
                'product_id'            => (int) $product->id,
                'product_name'          => (string) $product->name,
                'product_code'          => $product->code,
                'quantity'              => $quantity,
                'base_unit_price'       => $breakdown['base_unit_price'],
                'price_adjust_percent'  => $breakdown['price_adjust_percent'],
                'unit_price'            => $breakdown['unit_price'],
                'total_price'           => $lineTotal,
            ];

            // D2: advertir si supera stock, sin bloquear.
            if ($quantity > (int) $product->stock) {
                $stockWarnings[] = "{$product->name}: se piden {$quantity} y hay "
                    . (int) $product->stock . ' en stock.';
            }
        }

        $totals = $this->pricing->totals($items, $taxRate);

        return [
            'ok'              => true,
            'customer_id'     => (int) $client->id,
            'customer_name'   => (string) $client->name,
            'customer_type'   => (string) $client->type,
            'items'           => $items,
            'stock_warnings'  => $stockWarnings,
            'subtotal'        => $totals['subtotal'],
            'tax_rate'        => $totals['tax_rate'],
            'tax_amount'      => $totals['tax_amount'],
            'total'           => $totals['total'],
            'tax_rate_note'   => $taxRateNote,
        ];
    }
}
