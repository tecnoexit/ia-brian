<?php

namespace Tests\Unit\Agent;

use App\Models\Currency;
use App\Models\Product;
use App\Services\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Prueba obligatoria #4 (parte 1) — Fórmulas de precios idénticas al
 * frontend (frontend/src/lib/format.js y lib/items.js).
 *
 * Casos de referencia calculados a mano con las fórmulas JS:
 *   lista=1000, impuesto=21, profit=10, rate=1, factor=0
 *   costoBase   = 1000 * 1.21 * 1        = 1210.00
 *   unit ítem   = 1210 * 1.10            = 1331.00
 *   panel       = 1000 *1.21*1.00*1.10*1 = 1331.00
 * Con factor=5:
 *   panel       = 1210 * 1.05 * 1.10     = 1397.55
 *   unit ítem   = sigue 1331.00 (el ítem NO incluye factor)
 */
class PricingServiceTest extends TestCase
{
    use RefreshDatabase;

    private PricingService $pricing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pricing = new PricingService();
    }

    private function makeProduct(array $currency = [], array $product = []): Product
    {
        $c = Currency::create(array_merge(
            ['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0],
            $currency
        ));

        return Product::create(array_merge([
            'name'          => 'Producto',
            'code'          => 'P-' . uniqid(),
            'precio_lista'  => 1000,
            'price'         => 1210,
            'impuesto'      => 21,
            'profit_margin' => 10,
            'currency_id'   => $c->id,
            'stock'         => 5,
            'visibility'    => 'all',
        ], $product));
    }

    public function test_costo_base(): void
    {
        $p = $this->makeProduct();
        $p->load('currency');

        $this->assertSame(1210.0, round($this->pricing->costoBase($p), 2));
    }

    public function test_precio_unitario_de_item_cliente_regular(): void
    {
        $p = $this->makeProduct();
        $p->load('currency');

        // items.js: round2(round2(costoBase) * (1 + profit/100))
        $this->assertSame(1331.0, $this->pricing->itemUnitPrice($p, false));
    }

    public function test_precio_unitario_de_item_distribuidor_con_descuento(): void
    {
        $p = $this->makeProduct([
            'distribuidor_discount_enabled' => true,
        ], [
            'distribuidor_discount_enabled' => true,
            'distribuidor_discount_percent' => 30,
        ]);
        $p->load('currency');

        // Distribuidor con descuento habilitado: ajuste = 30% (no profit 10%).
        // 1210 * 1.30 = 1573.00
        $this->assertSame(1573.0, $this->pricing->itemUnitPrice($p, true));
        // Si el cliente es regular, manda profit_margin.
        $this->assertSame(1331.0, $this->pricing->itemUnitPrice($p, false));
    }

    public function test_distribuidor_sin_descuento_habilitado_usa_profit_margin(): void
    {
        $p = $this->makeProduct([], [
            'distribuidor_discount_enabled' => false,
            'distribuidor_discount_percent' => 50,
        ]);
        $p->load('currency');

        $this->assertSame(1331.0, $this->pricing->itemUnitPrice($p, true));
    }

    public function test_panel_price_incluye_factor_de_moneda(): void
    {
        $p = $this->makeProduct(['factor' => 5]);
        $p->load('currency');

        // panel = 1000 * 1.21 * 1.05 * 1.10 * 1 = 1397.55
        $this->assertSame(1397.55, $this->pricing->panelPrice($p, false));
        // El ítem de factura NO incluye factor: sigue 1331.00
        $this->assertSame(1331.0, $this->pricing->itemUnitPrice($p, false));
    }

    public function test_rate_de_moneda_aplica_al_costo_base(): void
    {
        $p = $this->makeProduct(['rate' => 2]);
        $p->load('currency');

        // costoBase = 1000 * 1.21 * 2 = 2420 → item = 2420 * 1.10 = 2662.00
        $this->assertSame(2662.0, $this->pricing->itemUnitPrice($p, false));
    }

    public function test_totales_con_iva(): void
    {
        $items = [
            ['quantity' => 2, 'unit_price' => 1331.00],
            ['quantity' => 1, 'unit_price' => 100.50],
        ];

        // subtotal = 2662 + 100.50 = 2762.50; IVA 21% = 580.125 → 580.13; total = 3342.63
        $totals = $this->pricing->totals($items, 21.0);

        $this->assertSame(2762.50, $totals['subtotal']);
        $this->assertSame(21.0, $totals['tax_rate']);
        $this->assertSame(580.13, $totals['tax_amount']);
        $this->assertSame(3342.63, $totals['total']);
    }

    public function test_totales_sin_iva_default_cero(): void
    {
        $totals = $this->pricing->totals([['quantity' => 3, 'unit_price' => 100.00]], 0.0);

        $this->assertSame(300.00, $totals['subtotal']);
        $this->assertSame(0.0, $totals['tax_amount']);
        $this->assertSame(300.00, $totals['total']);
    }
}
