<?php

namespace App\Services\Agent\Tools;

use App\Models\Product;
use App\Services\Agent\ToolContext;

/**
 * tool: buscar_producto
 * Réplica la búsqueda multi-palabra AND de ProductController::index
 * (name/code/description) y el filtro de visibilidad por rol, acotada a
 * 10 resultados y sin imágenes. Para roles sin permiso de precio
 * (deposito) oculta los campos de precio igual que el controlador.
 */
class BuscarProducto implements Tool
{
    public function name(): string
    {
        return 'buscar_producto';
    }

    public function description(): string
    {
        return 'Busca productos por nombre, código o descripción (varias palabras: todas deben '
            . 'coincidir). Devuelve máximo 10 resultados con id, nombre, código, stock y precios '
            . 'vigentes. Úsala para identificar productos antes de cotizar.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'consulta' => [
                    'type'        => 'string',
                    'description' => 'Texto a buscar (nombre, código o descripción del producto).',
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
        $words = preg_split('/\s+/', trim($args['consulta']), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $query = Product::query()
            ->select([
                'id', 'name', 'code', 'precio_lista', 'price', 'impuesto',
                'profit_margin', 'currency_id', 'stock',
                'distribuidor_discount_enabled', 'distribuidor_discount_percent',
                'visibility',
            ]);

        // Mismo filtro de visibilidad que ProductController::index.
        $role = $context->user->role;
        if ($role === 'cliente') {
            $query->where('visibility', '!=', 'distribuidor_only');
        } elseif ($role === 'distribuidor') {
            $query->where('visibility', '!=', 'regular_only');
        }

        // Búsqueda multi-palabra AND (idéntica al controlador).
        $query->where(function ($q) use ($words) {
            foreach ($words as $word) {
                $q->where(function ($sub) use ($word) {
                    $sub->where('name', 'like', "%{$word}%")
                        ->orWhere('code', 'like', "%{$word}%")
                        ->orWhere('description', 'like', "%{$word}%");
                });
            }
        });

        $products = $query->orderBy('name')->limit(10)->get();

        // Roles sin permiso de precios (mismo criterio que ProductController).
        $hidePrice = in_array($role, ['deposito'], true);

        $results = $products->map(function (Product $p) use ($hidePrice) {
            $row = [
                'id'       => (int) $p->id,
                'name'     => (string) $p->name,
                'code'     => $p->code,
                'stock'    => (int) $p->stock,
            ];

            if (! $hidePrice) {
                $row['precio_lista'] = (float) $p->precio_lista;
                $row['impuesto']     = (float) $p->impuesto;
                $row['price']        = (float) $p->price;
            }

            return $row;
        })->values()->all();

        return [
            'ok'        => true,
            'total'     => count($results),
            'productos' => $results,
            'nota'      => count($results) > 1
                ? 'Hay varias coincidencias: pedile al usuario que aclare cuál antes de continuar.'
                : null,
        ];
    }
}
