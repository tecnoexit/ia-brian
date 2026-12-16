<?php

namespace App\Services\Agent\Tools;

use App\Services\Agent\ToolContext;

/**
 * tool: buscar_productos
 *
 * Búsqueda en lote para listados/pedidos informales (FASE 9): recibe las
 * descripciones de cada línea del pedido y devuelve por cada una hasta 5
 * candidatos con un estado claro:
 *   - unico          → un solo producto posible (usar su id)
 *   - varios         → hay que preguntar al usuario cuál quiere
 *   - sin_resultados → no existe / hay que pedir otra descripción o código
 */
class BuscarProductos implements Tool
{
    public function __construct(private readonly BuscarProducto $buscar)
    {
    }

    public function name(): string
    {
        return 'buscar_productos';
    }

    public function description(): string
    {
        return 'Busca varios productos a la vez a partir de las descripciones de un listado o pedido '
            . 'informal (ej. items: [{descripcion:"10 bolsas de cemento"}, {descripcion:"5 discos de corte"}]). '
            . 'Devuelve hasta 5 candidatos por descripción con estado: unico (un solo producto), '
            . 'varios (ambiguo: preguntar al usuario cuál) o sin_resultados (pedir otra descripción o código). '
            . 'Usá esta herramienta en lugar de llamar buscar_producto varias veces.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'items' => [
                    'type'        => 'array',
                    'description' => 'Descripciones informales del pedido, una por ítem.',
                    'items'       => [
                        'type'       => 'object',
                        'properties' => [
                            'descripcion' => [
                                'type'        => 'string',
                                'description' => 'Descripción del producto tal como figura en el pedido (sin la cantidad).',
                            ],
                        ],
                        'required' => ['descripcion'],
                    ],
                ],
            ],
            'required'   => ['items'],
        ];
    }

    public function rules(): array
    {
        return [
            'items'                 => 'required|array|min:1|max:30',
            'items.*.descripcion'   => 'required|string|min:1|max:200',
        ];
    }

    public function execute(array $args, ToolContext $context): array
    {
        $resultados = [];

        foreach ($args['items'] as $item) {
            $descripcion = trim((string) $item['descripcion']);
            $productos = $this->buscar->find($descripcion, $context->user, 5);
            $total = count($productos);

            $resultados[] = [
                'descripcion' => mb_substr($descripcion, 0, 200),
                'total'       => $total,
                'estado'      => $total === 0 ? 'sin_resultados' : ($total === 1 ? 'unico' : 'varios'),
                'productos'   => $productos,
            ];
        }

        return [
            'ok'         => true,
            'total_items' => count($resultados),
            'resultados' => $resultados,
            'nota'       => 'Si un resultado es "varios" o "sin_resultados", pedile al usuario que aclare '
                . 'antes de crear el presupuesto. No elijas un producto por tu cuenta.',
        ];
    }
}
