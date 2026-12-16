<?php

namespace App\Services;

use App\Models\Product;

/**
 * Port a PHP de las fórmulas de precios del frontend
 * (frontend/src/lib/format.js y frontend/src/lib/items.js).
 *
 * IMPORTANTE: hasta hoy el backend NO calcula precios (confía en el
 * unit_price que envía el navegador). Este servicio existe para que el
 * agente IA (y la confirmación de borradores en FASE 5) calcule y
 * REVALIDE los importes del lado del servidor con la misma fórmula
 * que usaría el formulario manual.
 *
 * Fórmulas (replicadas 1:1):
 *  - costoBase          = round2( precio_lista * (1 + impuesto/100) * rate )
 *  - adjust             = distribuidor_discount_percent si (cliente
 *                         distribuidor y descuento habilitado), si no profit_margin
 *  - unit_price (ítem)  = round2( costoBase * (1 + adjust/100) )
 *  - priceRegular       = precio_lista * (1+impuesto/100) * (1+factor/100)
 *                          * (1+profit_margin/100) * rate   (precio del panel)
 */
class PricingService
{
    /**
     * Redondeo a 2 decimales (equivalente a round2() de format.js).
     * Precios siempre ≥ 0 en la práctica; Math.round de JS y round() de
     * PHP coinciden para valores positivos.
     */
    public function round2(float $value): float
    {
        return round($value, 2);
    }

    /**
     * Tasa de la moneda del producto. Equivale a num(currency?.rate ?? 1)
     * del frontend: moneda inexistente o rate null → 1; rate 0 se respeta.
     */
    public function rate(Product $product): float
    {
        $rate = $product->currency?->rate;

        return $rate === null ? 1.0 : (float) $rate;
    }

    /**
     * costoBase (format.js:45-49 + items.js:5):
     * costoCalculado * rate, con costoCalculado = precio_lista * (1 + impuesto/100).
     * Sin redondear (items.js redondea aparte con round2).
     */
    public function costoBase(Product $product): float
    {
        $base = (float) ($product->precio_lista ?? $product->price ?? 0);
        $impuesto = (float) ($product->impuesto ?? 0);

        return $base * (1 + $impuesto / 100) * $this->rate($product);
    }

    /**
     * Porcentaje de ajuste por defecto (format.js:62-67):
     * distribuidor con descuento habilitado → % de descuento distribuidor;
     * cualquier otro caso → margen de ganancia.
     */
    public function defaultAdjustPercent(Product $product, bool $isDistribuidor): float
    {
        if ($isDistribuidor && $product->distribuidor_discount_enabled) {
            return (float) $product->distribuidor_discount_percent;
        }

        return (float) $product->profit_margin;
    }

    /**
     * Precio unitario REAL de un ítem de factura/presupuesto
     * (lib/items.js:5-7). Es el precio que se factura: el agente debe
     * usar SIEMPRE este y no el precio del panel.
     */
    public function itemUnitPrice(Product $product, bool $isDistribuidor): float
    {
        $base = $this->round2($this->costoBase($product));
        $adjust = $this->defaultAdjustPercent($product, $isDistribuidor);

        return $this->round2($base * (1 + $adjust / 100));
    }

    /**
     * Detalle del precio de un ítem, útil para resúmenes del agente y
     * para revalidación antes de confirmar (mismos campos que viajan en
     * invoice_items).
     */
    public function itemPriceBreakdown(Product $product, bool $isDistribuidor): array
    {
        $base = $this->round2($this->costoBase($product));
        $adjust = $this->defaultAdjustPercent($product, $isDistribuidor);

        return [
            'base_unit_price'       => $base,
            'price_adjust_percent'  => $adjust,
            'unit_price'            => $this->round2($base * (1 + $adjust / 100)),
        ];
    }

    /**
     * Precio del panel de productos / catálogo (format.js:17-37).
     * Incluye factor de moneda y margen; NO es el precio del ítem de
     * factura. Se expone en consultar_precio solo como referencia
     * (`panel_price`) para que el LLM no confunda los dos (discrepancia
     * preexistente documentada en docs/AI_AGENT_AUDIT.md §5.1).
     */
    public function panelPrice(Product $product, bool $isDistribuidor): float
    {
        if ($isDistribuidor && $product->distribuidor_discount_enabled) {
            return $this->itemUnitPrice($product, true);
        }

        $base = (float) ($product->precio_lista ?? $product->price ?? 0);
        $impuesto = (float) ($product->impuesto ?? 0);
        $profit = (float) ($product->profit_margin ?? 0);
        $factor = (float) ($product->currency?->factor ?? 0);

        return $this->round2(
            $base * (1 + $impuesto / 100) * (1 + $factor / 100) * (1 + $profit / 100) * $this->rate($product)
        );
    }

    /**
     * Los LLM suelen enviar la tasa de documento como fracción (0.21 en
     * vez de 21). En este sistema el IVA es 0/5/10.5/21/27 (nunca < 1%):
     * cualquier valor en (0,1) se interpreta como fracción y se convierte
     * a porcentaje. Devuelve [tasa_normalizada, nota|null].
     *
     * @return array{0: float, 1: string|null}
     */
    public function normalizeTaxRate(float $rate): array
    {
        if ($rate > 0 && $rate < 1) {
            $percent = $rate * 100;

            return [$percent, "Se interpretó la tasa enviada ({$rate}) como fracción: se usó {$percent}%."];
        }

        return [$rate, null];
    }

    /**
     * Totales de un documento, mismas fórmulas que InvoiceController::store:
     *   subtotal    = Σ(cantidad * unit_price)
     *   tax_amount  = subtotal * tax_rate / 100
     *   total       = subtotal + tax_amount
     * El tax_rate lo aporta el caller (default 0, igual que la UI).
     */
    public function totals(array $items, float $taxRate): array
    {
        $subtotal = 0.0;

        foreach ($items as $item) {
            $subtotal += (int) $item['quantity'] * (float) $item['unit_price'];
        }

        $subtotal = $this->round2($subtotal);
        $taxAmount = $this->round2($subtotal * $taxRate / 100);

        return [
            'subtotal'   => $subtotal,
            'tax_rate'   => $taxRate,
            'tax_amount' => $taxAmount,
            'total'      => $this->round2($subtotal + $taxAmount),
        ];
    }
}
