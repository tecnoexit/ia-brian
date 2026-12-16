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
 * Prueba obligatoria #4 (parte 2) — tool consultar_precio.
 * El precio sale SIEMPRE del PricingService del servidor (nunca del LLM).
 */
class ConsultarPrecioTest extends TestCase
{
    use RefreshDatabase;

    private ToolRegistry $registry;
    private ToolContext $context;
    private int $productId;
    private int $distribuidorId;
    private int $regularId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = ToolRegistry::make();
        $this->context = new ToolContext(User::factory()->create(['role' => 'vendedor']));

        $currency = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 5]);
        $product = Product::create([
            'name'          => 'Bolsa de cemento',
            'code'          => 'CEM-50',
            'precio_lista'  => 1000,
            'price'         => 1210,
            'impuesto'      => 21,
            'profit_margin' => 10,
            'currency_id'   => $currency->id,
            'stock'         => 30,
            'visibility'    => 'all',
            'distribuidor_discount_enabled'  => true,
            'distribuidor_discount_percent'  => 30,
        ]);
        $this->productId = $product->id;

        $this->distribuidorId = Client::create([
            'name' => 'Distribuidor SA', 'type' => 'distribuidor', 'active' => true,
        ])->id;
        $this->regularId = Client::create([
            'name' => 'Juan Regular', 'type' => 'regular', 'active' => true,
        ])->id;
    }

    public function test_precio_para_cliente_regular(): void
    {
        $result = $this->registry->execute('consultar_precio', json_encode([
            'product_id' => $this->productId,
            'customer_id' => $this->regularId,
        ]), $this->context);

        $this->assertTrue($result['ok']);
        // Ítem real (sin factor): 1000*1.21*1.10 = 1331.00
        $this->assertSame(1331.00, $result['unit_price']);
        // Panel (con factor 5%): 1331 * 1.05 = 1397.55
        $this->assertSame(1397.55, $result['panel_price']);
        $this->assertSame('regular', $result['client_type']);
    }

    public function test_precio_para_distribuidor_con_descuento(): void
    {
        $result = $this->registry->execute('consultar_precio', json_encode([
            'product_id' => $this->productId,
            'customer_id' => $this->distribuidorId,
        ]), $this->context);

        // 1000*1.21 = 1210 → ajuste 30% → 1573.00 (idéntico al panel para distribuidor)
        $this->assertSame(1573.00, $result['unit_price']);
        $this->assertSame('distribuidor', $result['client_type']);
    }

    public function test_sin_customer_id_asume_regular(): void
    {
        $result = $this->registry->execute('consultar_precio', json_encode([
            'product_id' => $this->productId,
        ]), $this->context);

        $this->assertSame(1331.00, $result['unit_price']);
        $this->assertSame('regular', $result['client_type']);
    }

    public function test_rechaza_product_id_inexistente(): void
    {
        $result = $this->registry->execute('consultar_precio', json_encode([
            'product_id' => 999999,
        ]), $this->context);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Argumentos inválidos', $result['error']);
    }

    public function test_rechaza_argumentos_no_numericos(): void
    {
        $result = $this->registry->execute('consultar_precio', json_encode([
            'product_id' => 'DROP TABLE products',
        ]), $this->context);

        $this->assertFalse($result['ok']);
    }
}
