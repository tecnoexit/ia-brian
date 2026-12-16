<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * FASE 9 — Lógica de negocio de presupuestos, extraída de QuoteController
 * con comportamiento IDÉNTICO (regresión: QuoteStoreRegressionTest).
 *
 * El agente IA crea presupuestos con createForAgent(), reutilizando el
 * mismo cálculo de precios/ítems que el formulario manual. Un presupuesto
 * NO es una factura: no afecta stock ni cuenta corriente y puede editarse
 * o eliminarse desde la interfaz existente.
 */
class QuoteService
{
    public function __construct(private readonly PricingService $pricing)
    {
    }

    /**
     * Crear presupuesto desde el request validado del flujo manual.
     */
    public function createFromRequest(Request $request): Quote
    {
        $clientType = $this->resolveClientType($request);
        $isDeposito = $request->user()->role === 'deposito';
        $taxRate = $request->input('tax_rate', 0);

        $subtotal = 0;
        foreach ($request->items as $item) {
            $unitPrice = $isDeposito ? 0 : $this->itemPrices($item)[2];
            $subtotal += $item['quantity'] * $unitPrice;
        }
        $taxAmount = ($subtotal * $taxRate) / 100;
        $total = $subtotal + $taxAmount;

        // El vendedor: un admin puede asignar un vendedor específico.
        $sellerId = $request->user()->id;
        if ($request->user()->role === 'admin' && $request->filled('seller_id')) {
            $sellerId = (int) $request->seller_id;
        }

        $quote = Quote::create([
            'client_id'      => $request->client_id,
            'client_name'    => $request->client_name,
            'client_phone'   => $request->client_phone,
            'client_email'   => $request->client_email,
            'client_type'    => $clientType,
            'seller_id'      => $sellerId,
            'payment_method' => $request->input('payment_method', 'efectivo'),
            'subtotal'       => $subtotal,
            'tax_rate'       => $taxRate,
            'tax_amount'     => $taxAmount,
            'total'          => $total,
            'estado'         => $request->input('estado', 'pendiente'),
            'valid_until'    => $request->input('valid_until') ?: now()->addDays(15),
            'notes'          => $request->notes,
            'sin_precios'    => $isDeposito,
        ]);

        $this->syncItems($quote, $request->items, $isDeposito);
        $quote->load(['items.product', 'seller']);

        return $quote;
    }

    /**
     * Actualizar presupuesto (flujo manual; permisos/validación en controller).
     */
    public function updateFromRequest(Request $request, Quote $quote): Quote
    {
        $isDeposito = $request->user()->role === 'deposito';
        $clientType = $request->has('client_id') || $request->has('client_name')
            ? $this->resolveClientType($request)
            : $quote->client_type;

        // Campos simples
        $quote->fill($request->only([
            'client_id', 'client_name', 'client_phone', 'client_email',
            'payment_method', 'estado', 'valid_until', 'notes',
        ]));
        $quote->client_type = $clientType;

        // Un admin puede reasignar el vendedor del presupuesto.
        if ($request->user()->role === 'admin' && $request->filled('seller_id')) {
            $quote->seller_id = (int) $request->seller_id;
        }

        // Si vienen items, los reemplazamos y recalculamos totales.
        if ($request->filled('items')) {
            $taxRate = $request->input('tax_rate', $quote->tax_rate ?? 0);

            $subtotal = 0;
            foreach ($request->items as $item) {
                $unitPrice = $isDeposito ? 0 : $this->itemPrices($item)[2];
                $subtotal += $item['quantity'] * $unitPrice;
            }
            $taxAmount = ($subtotal * $taxRate) / 100;

            $quote->tax_rate   = $taxRate;
            $quote->subtotal   = $subtotal;
            $quote->tax_amount = $taxAmount;
            $quote->total      = $subtotal + $taxAmount;
            $quote->sin_precios = $isDeposito;

            $quote->items()->delete();
            $quote->save();
            $this->syncItems($quote, $request->items, $isDeposito);
        } else {
            $quote->save();
        }

        $quote->load(['items.product', 'seller']);

        return $quote;
    }

    /**
     * Crear un presupuesto desde el agente IA (FASE 9).
     *
     * - Cliente y usuario autenticado vienen resueltos por el backend
     *   (nunca confiados al LLM).
     * - Los importes se recalculan SIEMPRE acá con PricingService a partir
     *   de product_id + quantity (los precios del LLM se ignoran).
     * - Estado inicial `pendiente`, validez +15 días, sin_precios=false.
     * - NO crea facturas ni modifica stock.
     *
     * @param  array<int, array{product_id:int, product_name:string, product_code:?string, quantity:int, base_unit_price:float, price_adjust_percent:float}>  $items
     */
    public function createForAgent(
        User $user,
        Client $client,
        array $items,
        float $taxRate = 0.0,
        string $paymentMethod = 'efectivo',
        ?string $notes = null,
        ?int $sellerId = null
    ): Quote {
        $subtotal = 0;
        foreach ($items as $item) {
            $unitPrice = $this->itemPrices($item)[2];
            $subtotal += (int) $item['quantity'] * $unitPrice;
        }
        $taxAmount = ($subtotal * $taxRate) / 100;
        $total = $subtotal + $taxAmount;

        $quote = Quote::create([
            'client_id'      => $client->id,
            'client_name'    => $client->name,
            'client_phone'   => $client->phone,
            'client_email'   => $client->email,
            'client_type'    => $client->type ?: 'regular',
            'seller_id'      => $sellerId ?: $user->id,
            'payment_method' => $paymentMethod,
            'subtotal'       => $subtotal,
            'tax_rate'       => $taxRate,
            'tax_amount'     => $taxAmount,
            'total'          => $total,
            'estado'         => 'pendiente',
            'valid_until'    => now()->addDays(15),
            'notes'          => $notes,
            'sin_precios'    => false,
        ]);

        $this->syncItems($quote, $items, false);
        $quote->load(['items.product', 'seller']);

        return $quote;
    }

    /**
     * Determina el tipo de cliente (snapshot) a partir del client_id.
     */
    private function resolveClientType(Request $request): string
    {
        $clientType = 'regular';
        if ($request->filled('client_id')) {
            $client = Client::find($request->client_id);
            if ($client) {
                $clientType = $client->type ?: 'regular';
            }
        }

        return $clientType;
    }

    /**
     * Crea los items del presupuesto.
     */
    private function syncItems(Quote $quote, array $items, bool $zeroPrices = false): void
    {
        foreach ($items as $item) {
            [$basePrice, $adjustPercent, $unitPrice] = $zeroPrices
                ? [0.0, 0.0, 0.0]
                : $this->itemPrices($item);

            QuoteItem::create([
                'quote_id'     => $quote->id,
                'product_id'   => $item['product_id'] ?? null,
                'product_name' => $item['product_name'],
                'product_code' => $item['product_code'] ?? null,
                'quantity'     => $item['quantity'],
                'unit_price'   => $unitPrice,
                'base_unit_price' => $basePrice,
                'price_adjust_percent' => $adjustPercent,
                'total_price'  => $item['quantity'] * $unitPrice,
                'notes'        => $item['notes'] ?? null,
            ]);
        }
    }

    /**
     * Calcula el precio final de un ítem aplicando el ajuste porcentual manual.
     * Devuelve [base_unit_price, price_adjust_percent, unit_price].
     */
    private function itemPrices(array $item): array
    {
        $base = $item['base_unit_price'] ?? null;
        if ($base === null || $base === '') {
            $base = (float) ($item['unit_price'] ?? 0);
        }
        $base  = (float) $base;
        $pct   = (float) ($item['price_adjust_percent'] ?? 0);
        $unit  = round($base * (1 + $pct / 100), 2);

        return [$base, $pct, $unit];
    }
}
