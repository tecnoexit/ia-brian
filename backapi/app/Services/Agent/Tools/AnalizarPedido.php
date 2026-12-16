<?php

namespace App\Services\Agent\Tools;

use App\Models\Client;
use App\Models\Product;
use App\Services\Agent\ToolContext;
use App\Services\PricingService;

/**
 * tool: analizar_pedido (FASE 9)
 *
 * Resuelve un pedido informal en UNA sola llamada (clave para modelos
 * chicos/locales que hacen una tool por paso):
 *   - Busca cada descripción en el catálogo (top 5 candidatos) y clasifica
 *     el ítem como unico | varios | sin_resultados.
 *   - Busca el cliente indicado y clasifica igual.
 *   - Si TODO está resuelto (cliente único + todos los productos únicos),
 *     calcula el resumen con precios del servidor (PricingService) y
 *     devuelve `listo_para_crear = true` + `propuesta` con IDs y totales.
 *   - NO crea nada: sólo analiza. La creación es crear_presupuesto.
 *
 * El modelo usa el resultado para preguntar aclaraciones o mostrar el
 * resumen y pedir confirmación; al confirmar el usuario, vuelve a llamar
 * analizar_pedido (IDs frescos) y luego crear_presupuesto.
 */
class AnalizarPedido implements Tool
{
    public function __construct(
        private readonly BuscarProducto $buscarProducto,
        private readonly BuscarCliente $buscarCliente,
        private readonly PricingService $pricing,
    ) {
    }

    public function name(): string
    {
        return 'analizar_pedido';
    }

    public function description(): string
    {
        return 'Analiza un pedido informal SIN crear nada (no guarda nada). Recibe items: '
            . '[{descripcion, cantidad}] y opcionalmente cliente: nombre/teléfono/email tal como lo '
            . 'dijo el usuario, y tax_rate (porcentaje, default 0). Busca cada producto y el cliente, '
            . 'clasifica cada uno como unico | varios | sin_resultados y devuelve candidatos. Si todo '
            . 'está resuelto devuelve listo_para_crear=true y propuesta con customer_id, product_id, '
            . 'precios, subtotal, IVA y total. Usá esta ÚNICA herramienta para armar un presupuesto '
            . 'desde un listado (no busques cada producto por separado). Si listo_para_crear=false, '
            . 'usá los candidatos/faltantes para preguntar al usuario. Cuando el usuario confirme, '
            . 'volvé a llamar analizar_pedido y luego crear_presupuesto con los IDs devueltos.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'items'    => [
                    'type'        => 'array',
                    'description' => 'Ítems del pedido informal con su cantidad.',
                    'items'       => [
                        'type'       => 'object',
                        'properties' => [
                            'descripcion' => [
                                'type'        => 'string',
                                'description' => 'Descripción del producto tal como figura en el pedido (sin la cantidad).',
                            ],
                            'cantidad'    => [
                                'type'        => 'integer',
                                'minimum'     => 1,
                                'description' => 'Cantidad pedida (entero ≥ 1).',
                            ],
                        ],
                        'required' => ['descripcion', 'cantidad'],
                    ],
                ],
                'cliente'  => [
                    'type'        => 'string',
                    'description' => 'Nombre, teléfono o email del cliente tal como lo dijo el usuario (opcional).',
                ],
                'tax_rate' => [
                    'type'        => 'number',
                    'description' => 'Porcentaje de IVA a mostrar en el resumen (default 0).',
                ],
            ],
            'required'   => ['items'],
        ];
    }

    public function rules(): array
    {
        return [
            'items'              => 'required|array|min:1|max:20',
            'items.*.descripcion' => 'required|string|min:1|max:200',
            'items.*.cantidad'   => 'required|integer|min:1|max:1000000',
            'cliente'            => 'sometimes|nullable|string|max:200',
            'tax_rate'           => 'sometimes|nullable|numeric|min:0|max:100',
        ];
    }

    public function execute(array $args, ToolContext $context): array
    {
        [$taxRate, $taxRateNote] = $this->pricing->normalizeTaxRate((float) ($args['tax_rate'] ?? 0));

        // --- Cliente ---
        $clienteQuery = trim((string) ($args['cliente'] ?? ''));
        $clientes = $clienteQuery !== '' ? $this->buscarCliente->find($clienteQuery, 5) : [];
        $clienteEstado = match (count($clientes)) {
            0 => $clienteQuery === '' ? 'sin_datos' : 'sin_resultados',
            1 => 'unico',
            default => 'varios',
        };

        // --- Ítems ---
        $items = [];
        $faltantes = [];
        foreach ($args['items'] as $idx => $raw) {
            $descripcion = trim((string) $raw['descripcion']);
            $cantidad = (int) $raw['cantidad'];
            $productos = $this->buscarProducto->find($descripcion, $context->user, 5);
            $total = count($productos);
            $estado = $total === 0 ? 'sin_resultados' : ($total === 1 ? 'unico' : 'varios');

            $items[] = [
                'descripcion' => mb_substr($descripcion, 0, 200),
                'cantidad'    => $cantidad,
                'total'       => $total,
                'estado'      => $estado,
                'productos'   => $productos,
            ];

            $linea = ($idx + 1) . " \"{$descripcion}\"";
            if ($estado === 'varios') {
                $faltantes[] = "ítem {$linea}: hay {$total} productos posibles, el usuario debe elegir uno";
            } elseif ($estado === 'sin_resultados') {
                $faltantes[] = "ítem {$linea}: no se encontró ningún producto, pedir otra descripción o código";
            }
        }

        if ($clienteEstado === 'sin_datos') {
            $faltantes[] = 'cliente: falta indicar para quién es el presupuesto';
        } elseif ($clienteEstado === 'sin_resultados') {
            $faltantes[] = "cliente \"{$clienteQuery}\": no se encontró, pedir nombre/email/teléfono correcto o confirmar si es cliente nuevo";
        } elseif ($clienteEstado === 'varios') {
            $faltantes[] = 'cliente "'
                . mb_substr($clienteQuery, 0, 80)
                . '": hay varias coincidencias, el usuario debe elegir cuál';
        }

        $base = [
            'ok'             => true,
            'listo_para_crear' => false,
            'cliente'        => [
                'consulta' => $clienteQuery !== '' ? mb_substr($clienteQuery, 0, 200) : null,
                'estado'   => $clienteEstado,
                'total'    => count($clientes),
                'clientes' => $clientes,
            ],
            'items'          => $items,
            'faltantes'      => $faltantes,
            'tax_rate'       => $taxRate,
            'tax_rate_note'  => $taxRateNote,
        ];

        // Si falta algo, devolvemos el análisis para que el modelo pregunte.
        if ($faltantes !== []) {
            $base['nota'] = 'Todavía falta aclarar (ver faltantes). Pedile al usuario que elija entre los '
                . 'candidatos o indique otro producto/cliente. NO crees el presupuesto todavía.';

            return $base;
        }

        // --- Todo resuelto: calcular resumen con precios del servidor ---
        /** @var Client $client */
        $client = Client::findOrFail($clientes[0]['id']);
        $isDistribuidor = $client->isDistribuidor();

        $propuestaItems = [];
        $itemsParaTotales = [];
        $stockWarnings = [];

        foreach ($items as $i => $item) {
            /** @var Product $product */
            $product = Product::with('currency')->findOrFail($item['productos'][0]['id']);
            $breakdown = $this->pricing->itemPriceBreakdown($product, $isDistribuidor);
            $lineTotal = $this->pricing->round2($item['cantidad'] * $breakdown['unit_price']);

            $propuestaItems[] = [
                'product_id'     => (int) $product->id,
                'producto'       => (string) $product->name,
                'codigo'         => $product->code,
                'cantidad'       => (int) $item['cantidad'],
                'precio_unitario' => $breakdown['unit_price'],
                'total_linea'    => $lineTotal,
            ];
            $itemsParaTotales[] = ['quantity' => $item['cantidad'], 'unit_price' => $breakdown['unit_price']];

            // También dejamos product_id/estado explícito en la fila del ítem.
            $base['items'][$i]['product_id'] = (int) $product->id;
            $base['items'][$i]['producto'] = (string) $product->name;

            if ($item['cantidad'] > (int) $product->stock) {
                $stockWarnings[] = "{$product->name}: se piden {$item['cantidad']} y hay "
                    . (int) $product->stock . ' en stock.';
            }
        }

        $totals = $this->pricing->totals($itemsParaTotales, $taxRate);

        $base['listo_para_crear'] = true;
        $base['cliente_id'] = (int) $client->id;
        $base['cliente_nombre'] = (string) $client->name;
        $base['cliente_tipo'] = (string) $client->type;
        $base['propuesta'] = [
            'customer_id'    => (int) $client->id,
            'customer_name'  => (string) $client->name,
            'customer_type'  => (string) $client->type,
            'items'          => $propuestaItems,
            'subtotal'       => $totals['subtotal'],
            'tax_rate'       => $totals['tax_rate'],
            'tax_amount'     => $totals['tax_amount'],
            'total'          => $totals['total'],
        ];
        $base['stock_warnings'] = $stockWarnings;
        $base['nota'] = 'Todo resuelto (listo_para_crear=true). Mostrá el resumen de propuesta al usuario '
            . '(cliente, ítems, subtotal, IVA, total) y preguntale si confirma que armes el presupuesto. '
            . 'NO crees el presupuesto todavía. Cuando el usuario confirme explícitamente, volvé a llamar '
            . 'analizar_pedido con los mismos datos y luego llamá crear_presupuesto usando los '
            . 'customer_id y product_id actualizados.';

        return $base;
    }
}
