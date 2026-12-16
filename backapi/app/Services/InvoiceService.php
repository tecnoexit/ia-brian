<?php

namespace App\Services;

use App\Exceptions\DraftNotConfirmableException;
use App\Models\AgentDraft;
use App\Models\AgentActionLog;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * FASE 5 — Lógica de negocio de facturación, extraída de InvoiceController
 * con comportamiento IDÉNTICO (regresión: InvoiceStoreRegressionTest).
 *
 * El endpoint de confirmación del agente REUTILIZA createFromRequest vía
 * confirmDraft(): la venta confirmada por el usuario atraviesa el MISMO
 * servicio de facturación que el flujo manual, sin duplicar lógica.
 */
class InvoiceService
{
    public function __construct(private readonly PricingService $pricing)
    {
    }

    /**
     * Crear factura a partir de un request ya validado (flujo manual).
     * Reproduce exactamente el store() original del controller.
     */
    public function createFromRequest(Request $request): Invoice
    {
        // Resolver tipo de cliente (para snapshot)
        $clientType = 'regular';
        if ($request->filled('client_id')) {
            $client = Client::find($request->client_id);
            if ($client) {
                $clientType = $client->type ?: 'regular';
            }
        }

        $taxRate = $request->input('tax_rate', 21);

        // Calcular totales
        $subtotal = 0;
        foreach ($request->items as $item) {
            [, , $unitPrice] = $this->itemPrices($item);
            $subtotal += $item['quantity'] * $unitPrice;
        }
        $taxAmount = ($subtotal * $taxRate) / 100;
        $total = $subtotal + $taxAmount;

        // El vendedor que hizo la venta: si un admin factura un presupuesto
        // de un vendedor, se conserva el vendedor original.
        $sellerId = $request->user()->id;
        if ($request->user()->role === 'admin' && $request->filled('seller_id')) {
            $sellerId = (int) $request->seller_id;
        }

        $invoice = Invoice::create([
            'client_id' => $request->client_id,
            'client_name' => $request->client_name,
            'client_phone' => $request->client_phone,
            'client_email' => $request->client_email,
            'client_type' => $clientType,
            'seller_id' => $sellerId,
            'payment_method' => $request->payment_method,
            'subtotal' => $subtotal,
            'tax_rate' => $taxRate,
            'tax_amount' => $taxAmount,
            'total' => $total,
            'notes' => $request->notes,
            'modification_reason' => $request->modification_reason,
        ]);

        foreach ($request->items as $item) {
            [$basePrice, $adjustPercent, $unitPrice] = $this->itemPrices($item);
            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'product_id' => $item['product_id'] ?? null,
                'product_name' => $item['product_name'],
                'product_code' => $item['product_code'] ?? null,
                'quantity' => $item['quantity'],
                'unit_price' => $unitPrice,
                'base_unit_price' => $basePrice,
                'price_adjust_percent' => $adjustPercent,
                'total_price' => $item['quantity'] * $unitPrice,
                'notes' => $item['notes'] ?? null,
            ]);
        }

        return $invoice;
    }

    /**
     * Actualizar factura (solo admin, ya validado en el controller).
     * Reproduce exactamente el update() original.
     */
    public function updateFromRequest(Request $request, Invoice $invoice): Invoice
    {
        // Resolver tipo de cliente (snapshot)
        $clientType = 'regular';
        if ($request->filled('client_id')) {
            $client = Client::find($request->client_id);
            if ($client) {
                $clientType = $client->type ?: 'regular';
            }
        }

        $taxRate = $request->input('tax_rate', $invoice->tax_rate ?? 0);

        $subtotal = 0;
        foreach ($request->items as $item) {
            [, , $unitPrice] = $this->itemPrices($item);
            $subtotal += $item['quantity'] * $unitPrice;
        }
        $taxAmount = ($subtotal * $taxRate) / 100;

        $invoice->update([
            'client_id'      => $request->client_id,
            'client_name'    => $request->client_name,
            'client_phone'   => $request->client_phone,
            'client_email'   => $request->client_email,
            'client_type'    => $clientType,
            'payment_method' => $request->payment_method,
            'subtotal'       => $subtotal,
            'tax_rate'       => $taxRate,
            'tax_amount'     => $taxAmount,
            'total'          => $subtotal + $taxAmount,
            'notes'          => $request->notes,
            'modification_reason' => $request->modification_reason,
            'seller_id'      => $request->filled('seller_id') ? (int) $request->seller_id : $invoice->seller_id,
        ]);

        $invoice->items()->delete();
        foreach ($request->items as $item) {
            [$basePrice, $adjustPercent, $unitPrice] = $this->itemPrices($item);
            InvoiceItem::create([
                'invoice_id'   => $invoice->id,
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

        return $invoice;
    }

    /**
     * FASE 5 — Confirmar un borrador del agente y materializarlo como factura.
     *
     * Garantías:
     *  - Confirmación SÓLO por acción explícita del usuario autenticado
     *    (el ownership se resuelve en el controller antes de llegar acá).
     *  - Revalidación de precios contra el catálogo ACTUAL: si el precio
     *    cambió desde el borrador, NO se factura; se actualiza el borrador
     *    y se devuelve price_changed=true (el controller responde 409)
     *    para que el usuario revise y confirme de nuevo.
     *  - Revalidación de stock: se ADVIERTE, nunca se bloquea (D2).
     *  - Anti doble-confirmación: CAS pending→confirming + índice único
     *    de `confirmed_invoice_id` (a nivel BD) + transacción.
     *
     * @return array{price_changed: bool, price_changes: array, stock_warnings: array, invoice?: Invoice, draft?: AgentDraft}
     *
     * @throws DraftNotConfirmableException
     */
    public function confirmDraft(AgentDraft $draft, User $user): array
    {
        $draft->refresh();

        // Expiración primero: nada de facturar borradores vencidos.
        if ($draft->status === AgentDraft::STATUS_PENDING && $draft->expireIfDue()) {
            throw new DraftNotConfirmableException('El borrador venció. Prepará uno nuevo.');
        }

        // CAS (compare-and-set) anti doble-click/doble envío:
        // sólo una petición puede llevar el borrador de pending a confirming.
        $claimed = AgentDraft::query()
            ->whereKey($draft->id)
            ->where('status', AgentDraft::STATUS_PENDING)
            ->update(['status' => AgentDraft::STATUS_CONFIRMING, 'updated_at' => now()]);

        if ($claimed === 0) {
            throw new DraftNotConfirmableException(match ($draft->status) {
                AgentDraft::STATUS_CONFIRMED => 'Este borrador ya fue facturado.',
                AgentDraft::STATUS_EXPIRED   => 'El borrador venció. Prepará uno nuevo.',
                AgentDraft::STATUS_CONFIRMING => 'La confirmación ya está en curso.',
                default                      => 'El borrador no está pendiente de confirmación.',
            });
        }

        $draft->refresh();

        try {
            return DB::transaction(function () use ($draft, $user) {
                $isDistribuidor = $draft->client_type === 'distribuidor';
                $stockWarnings = [];
                $priceChanges = [];
                $subtotal = 0;
                $rows = [];

                foreach ($draft->items as $draftItem) {
                    $base = (float) $draftItem->base_unit_price;
                    $pct = (float) $draftItem->price_adjust_percent;

                    // REVALIDACIÓN DE PRECIOS: recalcula contra el catálogo
                    // actual. Si el producto ya no existe, usa el snapshot.
                    $product = $draftItem->product_id
                        ? Product::with('currency')->find($draftItem->product_id)
                        : null;

                    if ($product) {
                        $breakdown = $this->pricing->itemPriceBreakdown($product, $isDistribuidor);
                        $base = $breakdown['base_unit_price'];
                        $pct = $breakdown['price_adjust_percent'];

                        // REVALIDACIÓN DE STOCK: advierte, no bloquea (D2).
                        if ($draftItem->quantity > (int) $product->stock) {
                            $stockWarnings[] = "{$product->name}: se piden {$draftItem->quantity} y hay "
                                . (int) $product->stock . ' en stock.';
                        }
                    }

                    [, , $unitPrice] = $this->itemPrices([
                        'base_unit_price'      => $base,
                        'price_adjust_percent' => $pct,
                        'unit_price'           => $base,
                    ]);

                    // Precio cambiado desde que se preparó el borrador.
                    if ((float) $draftItem->unit_price !== (float) $unitPrice) {
                        $priceChanges[] = [
                            'product_name'   => $draftItem->product_name,
                            'old_unit_price' => (float) $draftItem->unit_price,
                            'new_unit_price' => (float) $unitPrice,
                        ];
                    }

                    $subtotal += $draftItem->quantity * $unitPrice;
                    $rows[] = ['item' => $draftItem, 'base' => $base, 'pct' => $pct, 'unit' => $unitPrice];
                }

                $taxRate = (float) $draft->tax_rate;
                $taxAmount = ($subtotal * $taxRate) / 100;

                // REVALIDACIÓN DE PRECIOS (diseño §8.1.2): si algún precio
                // cambió desde que se preparó el borrador NO se factura en
                // silencio. Se actualiza el snapshot del borrador al precio
                // vigente, vuelve a `pending` y se devuelve 409 price_changed
                // para que el usuario revise el nuevo resumen y confirme otra vez.
                if (! empty($priceChanges)) {
                    foreach ($rows as $row) {
                        $row['item']->update([
                            'base_unit_price'      => $row['base'],
                            'price_adjust_percent' => $row['pct'],
                            'unit_price'           => $row['unit'],
                            'total_price'          => $this->pricing->round2($row['item']->quantity * $row['unit']),
                        ]);
                    }

                    $draft->update([
                        'status'      => AgentDraft::STATUS_PENDING,
                        'subtotal'    => $subtotal,
                        'tax_rate'    => $taxRate,
                        'tax_amount'  => $taxAmount,
                        'total'       => $subtotal + $taxAmount,
                    ]);

                    return [
                        'price_changed'  => true,
                        'price_changes'  => $priceChanges,
                        'stock_warnings' => $stockWarnings,
                        'draft'          => $draft->fresh('items'),
                    ];
                }

                $client = $draft->client_id ? Client::find($draft->client_id) : null;

                $invoice = Invoice::create([
                    'client_id'   => $draft->client_id,
                    'client_name' => $draft->client_name,
                    'client_phone' => $client->phone ?? null,
                    'client_email' => $client->email ?? null,
                    'client_type' => $draft->client_type,
                    'seller_id'   => $user->id,
                    'payment_method' => $draft->payment_method,
                    'subtotal'    => $subtotal,
                    'tax_rate'    => $taxRate,
                    'tax_amount'  => $taxAmount,
                    'total'       => $subtotal + $taxAmount,
                    'notes'       => 'Borrador de venta del agente IA (nº ' . $draft->id . ')',
                    'modification_reason' => null,
                ]);

                foreach ($rows as $row) {
                    InvoiceItem::create([
                        'invoice_id'   => $invoice->id,
                        'product_id'   => $row['item']->product_id,
                        'product_name' => $row['item']->product_name,
                        'product_code' => $row['item']->product_code,
                        'quantity'     => $row['item']->quantity,
                        'unit_price'   => $row['unit'],
                        'base_unit_price' => $row['base'],
                        'price_adjust_percent' => $row['pct'],
                        'total_price'  => $row['item']->quantity * $row['unit'],
                        'notes'        => null,
                    ]);
                }

                // Sólo aquí (dentro de la transacción) el borrador queda
                // atado a SU factura: el índice único hace imposible que
                // dos facturas apunten al mismo borrador.
                $draft->markConfirmed($invoice->id);

                // Auditoría de la confirmación (acción del usuario, no del LLM).
                try {
                    AgentActionLog::create([
                        'user_id'         => $user->id,
                        'conversation_id' => $draft->conversation_id,
                        'action'          => 'confirmar_borrador',
                        'args'            => ['draft_id' => $draft->id],
                        'status'          => 'ok',
                        'draft_id'        => $draft->id,
                        'invoice_id'      => $invoice->id,
                    ]);
                } catch (Throwable $e) {
                    // La auditoría nunca debe tumbar la facturación.
                    \Illuminate\Support\Facades\Log::error('Agente: fallo al auditar confirmación', [
                        'error' => class_basename($e),
                    ]);
                }

                return [
                    'price_changed'  => false,
                    'price_changes'  => [],
                    'stock_warnings' => $stockWarnings,
                    'invoice'        => $invoice,
                ];
            });
        } catch (Throwable $e) {
            // Rollback del CAS: el borrador vuelve a pending (salvo que
            // otra petición lo haya avanzado ya).
            AgentDraft::query()
                ->whereKey($draft->id)
                ->where('status', AgentDraft::STATUS_CONFIRMING)
                ->update(['status' => AgentDraft::STATUS_PENDING, 'updated_at' => now()]);

            throw $e;
        }
    }

    /**
     * Calcula el precio final de un ítem aplicando el ajuste porcentual manual.
     * Devuelve [base_unit_price, price_adjust_percent, unit_price].
     * (Extraído sin cambios del controller: es la fórmula que usa la UI.)
     */
    public function itemPrices(array $item): array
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
