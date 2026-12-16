<?php

namespace Tests\Unit\Agent\Tools;

use App\Models\Client;
use App\Models\Currency;
use App\Models\Product;
use App\Models\User;
use App\Services\Agent\ToolContext;
use App\Services\Agent\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Prueba obligatoria #6 — Cálculo de importes (calcular_venta):
 * subtotal/IVA/total con la fórmula del servidor; el LLM sólo pasa
 * product_id y cantidad (nunca importes).
 */
class CalcularVentaTest extends TestCase
{
    use RefreshDatabase;

    private ToolRegistry $registry;
    private ToolContext $context;
    private int $regularId;
    private int $distribuidorId;
    private int $productId;
    private int $otherProductId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = ToolRegistry::make();
        $this->context = new ToolContext(User::factory()->create(['role' => 'vendedor']));

        $currency = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0]);

        $this->productId = Product::create([
            'name' => 'Bolsa de cemento', 'code' => 'CEM-50', 'precio_lista' => 1000,
            'price' => 1210, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currency->id, 'stock' => 30, 'visibility' => 'all',
        ])->id;

        $this->otherProductId = Product::create([
            'name' => 'Disco de corte', 'code' => 'DIS-7', 'precio_lista' => 500,
            'price' => 605, 'impuesto' => 21, 'profit_margin' => 10,
            'currency_id' => $currency->id, 'stock' => 2, 'visibility' => 'all',
        ])->id;

        $this->regularId = Client::create(['name' => 'Juan Regular', 'type' => 'regular', 'active' => true])->id;
        $this->distribuidorId = Client::create(['name' => 'Dist SA', 'type' => 'distribuidor', 'active' => true])->id;
    }

    public function test_calcula_subtotal_iva_y_total(): void
    {
        // unit cemento (regular) = 1000*1.21*1.10 = 1331.00
        // unit disco    (regular) = 500*1.21*1.10 = 665.50
        $result = $this->registry->execute('calcular_venta', json_encode([
            'customer_id' => $this->regularId,
            'tax_rate'    => 21,
            'items'       => [
                ['product_id' => $this->productId, 'quantity' => 2],
                ['product_id' => $this->otherProductId, 'quantity' => 1],
            ],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        // subtotal = 2*1331 + 665.50 = 3327.50
        $this->assertSame(3327.50, $result['subtotal']);
        // IVA 21% = 698.775 → 698.78 (round2)
        $this->assertSame(698.78, $result['tax_amount']);
        // total = 4026.28
        $this->assertSame(4026.28, $result['total']);
        $this->assertSame(1331.00, $result['items'][0]['unit_price']);
        $this->assertSame(2662.00, $result['items'][0]['total_price']);
    }

    public function test_tax_rate_default_es_cero_igual_que_la_ui(): void
    {
        $result = $this->registry->execute('calcular_venta', json_encode([
            'customer_id' => $this->regularId,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]), $this->context);

        $this->assertSame(0.0, $result['tax_rate']);
        $this->assertSame(0.0, $result['tax_amount']);
        $this->assertSame($result['subtotal'], $result['total']);
    }

    public function test_precios_de_distribuidor_se_calculan_en_el_servidor(): void
    {
        $result = $this->registry->execute('calcular_venta', json_encode([
            'customer_id' => $this->distribuidorId,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]), $this->context);

        // 1000*1.21 = 1210 sin descuento habilitado → profit 10% → 1331 (misuo que regular acá).
        $this->assertSame('distribuidor', $result['customer_type']);
        $this->assertCount(0, $result['stock_warnings']);
    }

    public function test_advierte_stock_insuficiente_sin_bloquear(): void
    {
        $result = $this->registry->execute('calcular_venta', json_encode([
            'customer_id' => $this->regularId,
            'items'       => [['product_id' => $this->otherProductId, 'quantity' => 50]],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertCount(1, $result['stock_warnings']);
        $this->assertStringContainsString('stock', $result['stock_warnings'][0]);
    }

    public function test_rechaza_cantidad_cero_negativa_o_texto(): void
    {
        foreach ([0, -3, 'abc'] as $badQuantity) {
            $result = $this->registry->execute('calcular_venta', json_encode([
                'customer_id' => $this->regularId,
                'items'       => [['product_id' => $this->productId, 'quantity' => $badQuantity]],
            ]), $this->context);

            $this->assertFalse($result['ok'], "Debía rechazar cantidad: " . var_export($badQuantity, true));
            $this->assertStringContainsString('Argumentos inválidos', $result['error']);
        }
    }

    public function test_rechaza_items_vacios_y_producto_inexistente(): void
    {
        $vacio = $this->registry->execute('calcular_venta', json_encode([
            'customer_id' => $this->regularId,
            'items'       => [],
        ]), $this->context);
        $this->assertFalse($vacio['ok']);

        $inexistente = $this->registry->execute('calcular_venta', json_encode([
            'customer_id' => $this->regularId,
            'items'       => [['product_id' => 999999, 'quantity' => 1]],
        ]), $this->context);
        $this->assertFalse($inexistente['ok']);
    }

    public function test_tax_rate_como_fraccion_se_normaliza_a_porcentaje(): void
    {
        // Los LLM suelen mandar 0.21 en vez de 21 (hallazgo con llama.cpp real).
        $result = $this->registry->execute('calcular_venta', json_encode([
            'customer_id' => $this->regularId,
            'tax_rate'    => 0.21,
            'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertSame(21.0, $result['tax_rate']);
        // 1331 * 21% = 279.51
        $this->assertSame(279.51, $result['tax_amount']);
        $this->assertNotNull($result['tax_rate_note']);
        $this->assertStringContainsString('21', $result['tax_rate_note']);
    }

    public function test_tax_rate_entero_o_cero_no_se_toca(): void
    {
        foreach ([0, 10.5, 21] as $rate) {
            $result = $this->registry->execute('calcular_venta', json_encode([
                'customer_id' => $this->regularId,
                'tax_rate'    => $rate,
                'items'       => [['product_id' => $this->productId, 'quantity' => 1]],
            ]), $this->context);

            $this->assertSame((float) $rate, $result['tax_rate']);
            $this->assertNull($result['tax_rate_note']);
        }
    }

    public function test_ignora_importes_que_intente_inyectar_el_llm(): void
    {
        // El esquema sólo acepta product_id y quantity; un "unit_price" extra
        // se descarta en la validación (validate() devuelve sólo las reglas)
        // y el cálculo sale del PricingService.
        $result = $this->registry->execute('calcular_venta', json_encode([
            'customer_id' => $this->regularId,
            'items'       => [[
                'product_id' => $this->productId,
                'quantity'   => 1,
                'unit_price' => 0.01,
                'total_price' => 0.01,
            ]],
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertSame(1331.00, $result['items'][0]['unit_price']);
    }
}
