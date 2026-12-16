<?php

namespace Tests\Unit\Agent\Tools;

use App\Models\Currency;
use App\Models\Product;
use App\Models\User;
use App\Services\Agent\ToolContext;
use App\Services\Agent\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Prueba obligatoria #5 — Consulta de stock (informativo; D2: advierte
 * pero no bloquea porque el sistema nunca descuenta stock).
 */
class ConsultarStockTest extends TestCase
{
    use RefreshDatabase;

    private ToolRegistry $registry;
    private ToolContext $context;
    private int $productId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = ToolRegistry::make();
        $this->context = new ToolContext(User::factory()->create(['role' => 'vendedor']));

        $currency = Currency::create(['name' => 'Peso', 'symbol' => '$', 'rate' => 1, 'factor' => 0]);
        $this->productId = Product::create([
            'name'         => 'Disco de corte',
            'code'         => 'DIS-7',
            'precio_lista' => 500,
            'price' => 605,
            'impuesto'     => 21,
            'currency_id'  => $currency->id,
            'stock'        => 12,
            'visibility'   => 'all',
        ])->id;
    }

    public function test_devuelve_stock_actual(): void
    {
        $result = $this->registry->execute('consultar_stock', json_encode([
            'product_id' => $this->productId,
        ]), $this->context);

        $this->assertTrue($result['ok']);
        $this->assertSame(12, $result['stock']);
        $this->assertNull($result['advertencia']);
    }

    public function test_cantidad_dentro_del_stock_no_advierte(): void
    {
        $result = $this->registry->execute('consultar_stock', json_encode([
            'product_id' => $this->productId,
            'cantidad'   => 12,
        ]), $this->context);

        $this->assertTrue($result['disponible']);
        $this->assertNull($result['advertencia']);
    }

    public function test_cantidad_superior_al_stock_advierte_sin_bloquear(): void
    {
        $result = $this->registry->execute('consultar_stock', json_encode([
            'product_id' => $this->productId,
            'cantidad'   => 50,
        ]), $this->context);

        // D2: advierte pero la herramienta responde ok (no bloquea).
        $this->assertTrue($result['ok']);
        $this->assertFalse($result['disponible']);
        $this->assertNotNull($result['advertencia']);
        $this->assertStringContainsString('Stock insuficiente', $result['advertencia']);
    }

    public function test_rechaza_cantidad_cero_o_negativa(): void
    {
        $result = $this->registry->execute('consultar_stock', json_encode([
            'product_id' => $this->productId,
            'cantidad'   => 0,
        ]), $this->context);

        $this->assertFalse($result['ok']);
    }

    public function test_rechaza_product_id_inexistente(): void
    {
        $result = $this->registry->execute('consultar_stock', json_encode([
            'product_id' => 999999,
        ]), $this->context);

        $this->assertFalse($result['ok']);
    }
}
