<?php

namespace App\Services\Agent\Tools;

use App\Models\Client;
use App\Models\Product;
use App\Services\Agent\ToolContext;
use App\Services\PricingService;

/**
 * tool: consultar_precio
 * Calcula el precio vigente de un producto con PricingService (port de
 * format.js/items.js) según el tipo de cliente (regular/distribuidor).
 * NUNCA acepta precios que no salgan de este cálculo del servidor.
 */
class ConsultarPrecio implements Tool
{
    public function __construct(private readonly PricingService $pricing)
    {
    }

    public function name(): string
    {
        return 'consultar_precio';
    }

    public function description(): string
    {
        return 'Devuelve el precio vigente de un producto para un cliente. Devuelve unit_price '
            . '(precio REAL que se factura, usar siempre para cotizar), panel_price (referencia '
            . 'del panel de productos) y el desglose base/ajuste. Requiere product_id; '
            . 'customer_id es opcional (si falta se usa precio para cliente regular).';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'product_id'  => [
                    'type'        => 'integer',
                    'description' => 'ID del producto.',
                ],
                'customer_id' => [
                    'type'        => 'integer',
                    'description' => 'ID del cliente (opcional). Si se conoce, pásalo siempre.',
                ],
            ],
            'required'   => ['product_id'],
        ];
    }

    public function rules(): array
    {
        return [
            'product_id'  => 'required|integer|exists:products,id',
            'customer_id' => 'sometimes|nullable|integer|exists:clients,id',
        ];
    }

    public function execute(array $args, ToolContext $context): array
    {
        /** @var Product $product */
        $product = Product::with('currency')->findOrFail($args['product_id']);

        $clientType = null;
        if (! empty($args['customer_id'])) {
            /** @var Client $client */
            $client = Client::findOrFail($args['customer_id']);
            $clientType = $client->type;
        }

        $isDistribuidor = ToolContext::isDistribuidor($clientType);
        $breakdown = $this->pricing->itemPriceBreakdown($product, $isDistribuidor);

        return [
            'ok'                => true,
            'product_id'        => (int) $product->id,
            'name'              => (string) $product->name,
            'code'              => $product->code,
            'currency_symbol'   => $product->currency?->symbol ?? '$',
            'client_type'       => $clientType ?? 'regular',
            'unit_price'        => $breakdown['unit_price'],
            'base_unit_price'   => $breakdown['base_unit_price'],
            'price_adjust_percent' => $breakdown['price_adjust_percent'],
            'panel_price'       => $this->pricing->panelPrice($product, $isDistribuidor),
            'stock'             => (int) $product->stock,
        ];
    }
}
