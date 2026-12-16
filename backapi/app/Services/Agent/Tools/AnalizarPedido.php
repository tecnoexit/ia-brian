<?php

namespace App\Services\Agent\Tools;

use App\Services\Agent\SellerDirectory;
use App\Services\Agent\ToolContext;

/**
 * tool: analizar_pedido (FASE 9)
 *
 * Resuelve un pedido informal en UNA sola llamada, con foco en reconocer
 * PRODUCTOS, CANTIDADES y CLIENTE (sin precios ni stock: eso distrae al
 * modelo local y no hace falta para confirmar el pedido):
 *   - Busca cada descripción en el catálogo (top 5 candidatos: id, nombre,
 *     código) y clasifica el ítem como unico | varios | sin_resultados.
 *   - Busca el cliente indicado y clasifica igual.
 *   - Si TODO está resuelto (cliente único + todos los productos únicos),
 *     devuelve listo_para_crear = true + propuesta con IDs y cantidades.
 *   - NO crea nada y NO calcula precios ni totales: la creación/importes
 *     son responsabilidad de crear_presupuesto (QuoteService/PricingService).
 *
 * Cuando falta algo, devuelve `faltantes` para que el modelo pregunte al
 * vendedor (¿para qué cliente es?, ¿cuál de los productos?, otra
 * descripción/código) en vez de adivinar.
 */
class AnalizarPedido implements Tool
{
    public function __construct(
        private readonly BuscarProducto $buscarProducto,
        private readonly BuscarCliente $buscarCliente,
        private readonly SellerDirectory $sellers,
    ) {
    }

    public function name(): string
    {
        return 'analizar_pedido';
    }

    public function description(): string
    {
        return 'Analiza un pedido informal SIN crear nada (no guarda nada y no calcula precios ni '
            . 'stock). Recibe items: [{descripcion, cantidad}] y opcionalmente cliente: '
            . 'nombre/teléfono/email tal como lo dijo el usuario. Busca cada producto y el cliente, '
            . 'clasifica cada uno como unico | varios | sin_resultados y devuelve candidatos (id, '
            . 'nombre, código). Si todo está resuelto devuelve listo_para_crear=true y propuesta con '
            . 'customer_id y los product_id + cantidades. Usá esta ÚNICA herramienta para armar un '
            . 'presupuesto desde un listado (no busques cada producto por separado). Si '
            . 'listo_para_crear=false, usá faltantes para preguntarle al vendedor. Cuando el '
            . 'vendedor confirme, volvé a llamar analizar_pedido y luego crear_presupuesto con los '
            . 'IDs devueltos. Si el usuario actual es admin, devuelve también `vendedores` (id, '
            . 'nombre, rol) para preguntarle a qué vendedor asignar el presupuesto.';
    }

    public function parameters(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'items'   => [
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
                'cliente' => [
                    'type'        => 'string',
                    'description' => 'Nombre, teléfono o email del cliente tal como lo dijo el usuario (opcional).',
                ],
            ],
            'required'   => ['items'],
        ];
    }

    public function rules(): array
    {
        return [
            'items'               => 'required|array|min:1|max:20',
            'items.*.descripcion' => 'required|string|min:1|max:200',
            'items.*.cantidad'    => 'required|integer|min:1|max:1000000',
            'cliente'             => 'sometimes|nullable|string|max:200',
        ];
    }

    public function execute(array $args, ToolContext $context): array
    {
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

            // Sólo id/nombre/código para que el modelo elija sin distraerse
            // con precios, stock ni datos internos.
            $candidatos = array_map(fn (array $p) => [
                'id'   => (int) $p['id'],
                'name' => (string) $p['name'],
                'code' => $p['code'] ?? null,
            ], $productos);

            $total = count($candidatos);
            $estado = $total === 0 ? 'sin_resultados' : ($total === 1 ? 'unico' : 'varios');

            $items[] = [
                'descripcion' => mb_substr($descripcion, 0, 200),
                'cantidad'    => $cantidad,
                'total'       => $total,
                'estado'      => $estado,
                'productos'   => $candidatos,
            ];

            $linea = ($idx + 1) . " \"{$descripcion}\"";
            if ($estado === 'varios') {
                $faltantes[] = "ítem {$linea}: hay {$total} productos posibles, el vendedor debe elegir uno";
            } elseif ($estado === 'sin_resultados') {
                $faltantes[] = "ítem {$linea}: no se encontró ningún producto, pedirle al vendedor otra descripción o código";
            }
        }

        if ($clienteEstado === 'sin_datos') {
            $faltantes[] = 'cliente: falta indicar para quién es el presupuesto; preguntarle al vendedor';
        } elseif ($clienteEstado === 'sin_resultados') {
            $faltantes[] = "cliente \"{$clienteQuery}\": no se encontró, pedirle al vendedor nombre/email/teléfono correcto o confirmar si es cliente nuevo";
        } elseif ($clienteEstado === 'varios') {
            $faltantes[] = 'cliente "'
                . mb_substr($clienteQuery, 0, 80)
                . '": hay varias coincidencias, el vendedor debe elegir cuál';
        }

        $base = [
            'ok'              => true,
            'listo_para_crear' => false,
            'cliente'         => [
                'consulta' => $clienteQuery !== '' ? mb_substr($clienteQuery, 0, 200) : null,
                'estado'   => $clienteEstado,
                'total'    => count($clientes),
                'clientes' => $clientes,
            ],
            'items'           => $items,
            'faltantes'       => $faltantes,
        ];

        // Un admin debe elegir a qué vendedor asignar el presupuesto.
        $vendedores = $context->user->role === 'admin'
            ? $this->sellers->options($context->user)
            : null;
        if ($vendedores !== null) {
            $base['vendedores'] = $vendedores;
        }

        // Si falta algo, devolvemos el análisis para que el modelo pregunte
        // al vendedor y no adivine.
        if ($faltantes !== []) {
            $base['nota'] = 'Todavía falta aclarar (ver faltantes). Preguntale al vendedor: si falta el '
                . 'cliente, para quién es; si un ítem es varios o sin_resultados, que elija o pase otra '
                . 'descripción/código. No adivines ni elijas por tu cuenta. NO crees el presupuesto todavía.';

            return $base;
        }

        // --- Todo resuelto: propuesta sólo con IDs, productos y cantidades ---
        $propuestaItems = [];
        foreach ($items as $i => $item) {
            $producto = $item['productos'][0];
            $base['items'][$i]['product_id'] = (int) $producto['id'];
            $base['items'][$i]['producto'] = (string) $producto['name'];

            $propuestaItems[] = [
                'product_id' => (int) $producto['id'],
                'producto'   => (string) $producto['name'],
                'codigo'     => $producto['code'] ?? null,
                'cantidad'   => (int) $item['cantidad'],
            ];
        }

        $base['listo_para_crear'] = true;
        $base['cliente_id'] = (int) $clientes[0]['id'];
        $base['cliente_nombre'] = (string) $clientes[0]['name'];
        $base['cliente_tipo'] = (string) $clientes[0]['type'];
        $base['propuesta'] = [
            'customer_id'   => (int) $clientes[0]['id'],
            'customer_name' => (string) $clientes[0]['name'],
            'customer_type' => (string) $clientes[0]['type'],
            'items'         => $propuestaItems,
        ];
        $base['nota'] = 'Todo resuelto (listo_para_crear=true). Mostrá al vendedor el cliente y la lista '
            . 'de productos con cantidades (SIN precios ni stock) y preguntale: "¿Confirmás que arme el '
            . 'presupuesto para <cliente> con estos productos y cantidades?". '
            . ($vendedores !== null
                ? 'Como el usuario actual es admin, preguntá TAMBIÉN a qué vendedor asignar el presupuesto, '
                    . 'mostrando las opciones de "vendedores" (nombre y rol; si dice "a mí"/"yo mismo" usá '
                    . 'la opción con actual=true). Al crear pasá seller_id. '
                : '')
            . 'NO crees el presupuesto todavía. Cuando el vendedor confirme, volvé a llamar analizar_pedido '
            . 'con los mismos datos y luego llamá crear_presupuesto usando los customer_id y product_id '
            . 'actualizados.';

        return $base;
    }
}
