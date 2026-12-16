<?php

namespace App\Services\Agent\Tools;

use App\Models\Product;
use App\Services\Agent\ToolContext;

/**
 * tool: consultar_stock
 * Stock informativo. OJO: el sistema actual NUNCA descuenta stock en las
 * ventas (ver auditoría §3.3), por lo que esta herramienta sólo ADVIERTE
 * si la cantidad pedida supera el stock; no bloquea nada (decisión D2
 * aprobada: advertir, no bloquear).
 */
class ConsultarStock implements Tool
{
    public function name(): string
    {
        return 'consultar_stock';
    }

    public function description(): string
    {
        return 'Devuelve el stock actual de un producto y, si pasas cantidad, avisa si supera '
            . 'lo disponible. El stock es orientativo (puede no reflejar reservas): ante '
            . 'diferencias, consultá con un responsable.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'product_id' => [
                    'type'        => 'integer',
                    'description' => 'ID del producto.',
                ],
                'cantidad'   => [
                    'type'        => 'integer',
                    'description' => 'Cantidad pensada (opcional), para verificar disponibilidad.',
                    'minimum'     => 1,
                ],
            ],
            'required'   => ['product_id'],
        ];
    }

    public function rules(): array
    {
        return [
            'product_id' => 'required|integer|exists:products,id',
            'cantidad'   => 'sometimes|nullable|integer|min:1|max:1000000',
        ];
    }

    public function execute(array $args, ToolContext $context): array
    {
        /** @var Product $product */
        $product = Product::findOrFail($args['product_id']);

        $stock = (int) $product->stock;
        $cantidad = isset($args['cantidad']) && $args['cantidad'] !== null
            ? (int) $args['cantidad']
            : null;

        $advertencia = null;
        if ($cantidad !== null && $cantidad > $stock) {
            $advertencia = "Stock insuficiente: se pidieron {$cantidad} y hay {$stock} disponibles. "
                . 'Informalo al usuario; no bloquea la preparación del borrador.';
        }

        return [
            'ok'          => true,
            'product_id'  => (int) $product->id,
            'name'        => (string) $product->name,
            'code'        => $product->code,
            'stock'       => $stock,
            'cantidad'    => $cantidad,
            'disponible'  => $cantidad === null ? $stock >= 0 : $stock >= $cantidad,
            'advertencia' => $advertencia,
        ];
    }
}
