<?php

namespace App\Services\Agent\Tools;

use App\Models\Client;
use App\Models\Product;
use App\Models\Quote;
use App\Models\User;
use App\Services\Agent\SellerDirectory;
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
        private readonly SellerDirectory $sellers,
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
            . 'efectivo) y notes. Si el usuario actual es ADMIN, es obligatorio seller_id (ID del '
            . 'vendedor/administrador elegido por el admin; opciones en "vendedores" de '
            . 'analizar_pedido). Usala SOLO cuando el usuario confirmó cliente, listado y (si es '
            . 'admin) el vendedor al que asignar. Devuelve quote_id para revisarlo en Presupuestos.';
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
                'seller_id'      => [
                    'type'        => 'integer',
                    'description' => 'Obligatorio si el usuario actual es admin: ID del vendedor/administrador elegido para asignar el presupuesto (opciones en "vendedores" de analizar_pedido).',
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
            'seller_id'          => 'sometimes|nullable|integer|exists:users,id',
        ];
    }

    public function execute(array $args, ToolContext $context): array
    {
        /** @var Client $client */
        $client = Client::findOrFail($args['customer_id']);

        if (! $client->active) {
            return ['ok' => false, 'error' => 'El cliente está inactivo. Elegí otro cliente activo.'];
        }

        // Asignación del vendedor: un vendedor autenticado crea a su nombre;
        // un admin DEBE indicar seller_id (previamente preguntó al usuario).
        $user = $context->user;
        $sellerId = null;
        if ($user->role === 'admin') {
            if (empty($args['seller_id'])) {
                return [
                    'ok'         => false,
                    'error'      => 'Falta seller_id: sos admin, preguntale al usuario a qué vendedor asignar '
                        . 'el presupuesto (o si lo asigna a sí mismo) y volvé a llamar con seller_id.',
                    'vendedores' => $this->sellers->options($user),
                ];
            }

            /** @var User|null $seller */
            $seller = User::find((int) $args['seller_id']);
            if (! $seller || ! in_array($seller->role, ['admin', 'vendedor'], true)) {
                return [
                    'ok'         => false,
                    'error'      => 'El seller_id indicado no corresponde a un vendedor o administrador válido.',
                    'vendedores' => $this->sellers->options($user),
                ];
            }

            $sellerId = (int) $seller->id;
        }

        $isDistribuidor = $client->isDistribuidor();
        [$taxRate, $taxRateNote] = $this->pricing->normalizeTaxRate((float) ($args['tax_rate'] ?? 0));
        $paymentMethod = $args['payment_method'] ?? 'efectivo';
        $notes = isset($args['notes']) && trim((string) $args['notes']) !== ''
            ? trim((string) $args['notes'])
            : null;

        $items = [];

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
        }

        $totals = $this->pricing->totals($items, $taxRate);

        // Transacción: presupuesto + ítems como unidad atómica (mismo camino
        // que el formulario manual a través de QuoteService).
        /** @var Quote $quote */
        $quote = DB::transaction(function () use ($user, $client, $items, $taxRate, $paymentMethod, $notes, $sellerId) {
            return $this->quotes->createForAgent(
                $user,
                $client,
                $items,
                $taxRate,
                $paymentMethod,
                $notes,
                $sellerId
            );
        });

        return [
            'ok'             => true,
            'quote_id'       => (int) $quote->id,
            'status'         => $quote->estado,
            'seller_id'      => (int) $quote->seller_id,
            'seller_name'    => $quote->seller?->name,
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
